<?php
/**
 * The host object (main item FOG deals with
 *
 * PHP version 7.4+
 *
 * @category Host
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0.txt GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Agent\WakeRelay;
use FOG\Assign\Resolver;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGController;
use FOG\Boot\FosTlsPin;
use FOG\Boot\SecureBootState;
use FOG\Boot\UbootTftpSync;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Exception\DeployRefused;
use FOG\Exception\DuplicateKey;
use FOG\Exception\ServerFault;
use FOG\Managers\BundleAssociationManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\MACAddressAssociationManager;
use FOG\Managers\PrinterAssociationManager;
use FOG\Managers\SnapinAssociationManager;
use FOG\Managers\SnapinJobManager;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\SoftwareAssociationManager;
use FOG\Managers\TaskManager;
use FOG\Net\NetworkScopes;
use FOG\Net\NodeIdentity;
use FOG\Router\ApiVersion;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Idempotency;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Router\RouteProblem;
use FOG\TaskHandling\TaskOrder;
use FOG\Service\NodeWrites;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\MaintenanceInventory;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareApproval;
use FOG\Util\ImageSource;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;
use FOG\Webhook\EntityEvents;

/**
 * The host object (main item FOG deals with
 *
 * @category Host
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0.txt GPLv3
 * @link     https://fogproject.org
 */
class Host extends FOGController
{
    /**
     * The codes of a failed client authentication (recordAuthFailure()).
     */
    const AUTH_FAIL_CODES = ['ist', 'dec'];
    const MAINTENANCE_ENABLED = 'FOG_FIRMWARE_MAINTENANCE_HOSTS';
    const MAINTENANCE_SITE = 'FOG_FIRMWARE_MAINTENANCE_SITE';

    /**
     * Internal classification of the loaded row.
     *
     * @var bool|null
     */
    private $maintenanceOnly;

    /**
     * Whether the database does not have the maintenance column yet. An
     * update puts the new files in place before it runs the schema step, and
     * machines register and finish tasks in between. No host is reserved then.
     *
     * @return bool False also when the columns cannot be read.
     */
    private static function _beforeMaintenanceColumn(): bool
    {
        $columns = DatabaseManager::tableColumns('hosts');
        return $columns && !in_array('hostmaintenanceonly', $columns, true);
    }

    /**
     * SQL boundary for ordinary host lists and pickers. Internal firmware
     * lookups bind their maintenance host by MAC and boot proof.
     *
     * @param string $idExpr Trusted SQL expression for the host ID.
     */
    public static function regularHostWhere(string $idExpr): ?string
    {
        return self::_beforeMaintenanceColumn() ? null
            : $idExpr . ' NOT IN (SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1)';
    }

    /**
     * SQL for the temporary hosts, as regularHostWhere() is for the others.
     *
     * @param string     $idExpr Trusted SQL expression for the host ID.
     * @param int[]|null $sites  Only the hosts of these sites, or null for all.
     *                           A host with no recorded site is in no list.
     *
     * @return string|null Null when there can be no such host.
     */
    public static function maintenanceHostWhere(string $idExpr, ?array $sites = null): ?string
    {
        if ([] === $sites || self::_beforeMaintenanceColumn()) {
            return null;
        }
        return $idExpr . ' IN (SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1'
            . (null === $sites ? '' : ' AND hostMaintenanceSiteID IN ('
                . implode(',', array_map('intval', $sites)) . ')') . ')';
    }

    /**
     * The sites whose temporary hosts a user may know of.
     *
     * @return int[]|null Null for no limit. A failed read gives no site.
     */
    public static function maintenanceSites(int $userID): ?array
    {
        return SiteScope::sitesInUse() && !SiteScope::isUnscoped($userID)
            ? array_map('intval', SiteScope::userSiteIDs($userID)) : null;
    }

    /**
     * Leaves the temporary hosts out of a list that has a regular host too.
     * A shared USB or dock adapter can be reserved while a registered
     * computer uses it, and that computer is the regular host.
     *
     * @param array $hostIDs Host IDs that one request matched.
     *
     * @return array The list as it was when only temporary hosts are in it,
     *               or when they cannot be read.
     */
    public static function preferRegular(array $hostIDs): array
    {
        $where = self::maintenanceHostWhere('hostID');
        $ids = self::positiveIntIds($hostIDs);
        if (null === $where || !$ids) {
            return $hostIDs;
        }
        try {
            $rows = self::$DB->query(
                'SELECT hostID FROM hosts WHERE hostID IN (' . implode(',', $ids) . ') AND ' . $where
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        } catch (\Throwable $e) {
            // The vote on the MACs decides without this filter, and it refuses
            // a tie. The request can miss its regular host once, but it never
            // gets a host that has none of its MACs.
            return $hostIDs;
        }
        return array_diff($hostIDs, is_array($rows) ? array_column($rows, 'hostID') : []) ?: $hostIDs;
    }

    /**
     * Whether this temporary host has a live task or a firmware write with no
     * known result. A failed read answers yes, so the reservation stays.
     */
    public function hasMaintenanceWork(): bool
    {
        try {
            $unresolved = self::_unresolvedMaintenanceCondition();
            $count = self::$DB->query(
                'SELECT COUNT(*) AS n FROM tasks WHERE taskHostID = :host AND (taskStateID IN ('
                . self::_liveTaskStates() . ')' . ('' === $unresolved ? '' : ' OR (' . $unresolved . ')') . ')',
                [],
                [':host' => (int)$this->get('id')]
            )->fetch(\PDO::FETCH_ASSOC)->get('n');
        } catch (\Throwable $e) {
            return true;
        }
        return !is_numeric($count) || (int)$count > 0;
    }

    /** Refuse ordinary identity operations before they claim a reserved MAC. */
    public static function hasReservedMacs(array $macs, bool $currentRead = false): bool
    {
        if (!$macs || self::_beforeMaintenanceColumn()) {
            return false;
        }
        $params = [];
        foreach (array_values($macs) as $index => $mac) {
            $params[':mac' . $index] = self::macToLower($mac);
        }
        $result = self::$DB->query(
            'SELECT m.hmHostID FROM hostMAC m JOIN hosts h ON h.hostID = m.hmHostID '
            . 'WHERE h.hostMaintenanceOnly = 1 AND m.hmMAC IN (' . implode(',', array_keys($params)) . ') LIMIT 1'
            . ($currentRead ? ' FOR UPDATE' : ''),
            [],
            $params
        )->fetch()->get();
        if (self::$DB->error !== false) {
            throw new \RuntimeException(_('Could not check the firmware maintenance MAC reservation.'), 503);
        }
        return (bool)$result;
    }

    /**
     * Serialize the regular MAC upserts with temporary admission. The locks
     * are taken in one order, so two batches cannot wait for each other.
     *
     * @param string[] $macs The MACs the work writes.
     */
    public static function withMaintenanceMacLock(array $macs, callable $work)
    {
        $macs = array_unique(array_map('strtolower', $macs));
        sort($macs);
        $db = self::$DB->link();
        $held = [];
        try {
            foreach ($macs as $mac) {
                $name = 'fog_fw_mac.' . substr(hash('sha256', self::$DB->dbName() . ':' . $mac), 0, 40);
                $lock = $db->prepare('SELECT GET_LOCK(:name, 5)');
                $lock->execute([':name' => $name]);
                $got = (int)$lock->fetchColumn();
                $lock->closeCursor();
                if ($got !== 1) {
                    throw new \RuntimeException(_('The MAC is being assigned. Retry in a moment.'), 409);
                }
                $held[] = $name;
            }
            return $work();
        } finally {
            foreach ($held as $name) {
                $release = $db->prepare('SELECT RELEASE_LOCK(:name)');
                $release->execute([':name' => $name]);
                $release->closeCursor();
            }
        }
    }

    /**
     * Run a write that gives MACs to a regular host. The write is an upsert,
     * so without this check it takes a MAC from its temporary host. Every
     * hostMAC writer of the ORM comes through here.
     *
     * @param array    $macs  The MACs the write names.
     * @param callable $write The write.
     *
     * @throws \RuntimeException 409 when a temporary host holds one of them.
     *
     * @return mixed What the write returns.
     */
    public static function withUnreservedMacs(array $macs, callable $write)
    {
        $macs = array_values(array_diff(array_map([self::class, 'macToLower'], $macs), ['']));
        if (!$macs || self::_beforeMaintenanceColumn()) {
            return $write();
        }
        return self::withMaintenanceMacLock($macs, static function () use ($macs, $write) {
            if (self::hasReservedMacs($macs, true)) {
                // The text does not say that a temporary host holds the MAC.
                throw new \RuntimeException(_('A MAC address is already in use.'), 409);
            }
            return $write();
        });
    }

    /**
     * The separate maintenance view is restricted to administrators and
     * their sites. Ordinary host view rights never expose these records.
     *
     * @return array[]
     */
    public static function maintenanceReservations(User $user, int $limit = 100): array
    {
        $userID = (int)$user->get('id');
        if (!Authorization::can('*', $userID) || self::_beforeMaintenanceColumn()) {
            return [];
        }
        $where = '';
        $ids = self::maintenanceSites($userID);
        if (null !== $ids) {
            if (!$ids) {
                return [];
            }
            $where = ' AND h.hostMaintenanceSiteID IN (' . implode(',', $ids) . ')';
        }
        $rows = self::$DB->query(
            'SELECT h.hostID, h.hostMaintenanceSiteID, m.hmMAC, '
            . "(SELECT alType FROM auditLog WHERE alSubjectType = 'site' "
            . 'AND alSubjectID = COALESCE(h.hostMaintenanceSiteID, 0) AND alSubjectLabel = CAST(h.hostID AS CHAR) '
            . "AND alType IN ('firmware.maintenance.inventory-reported', 'firmware.maintenance.metadata-verified', "
            . "'firmware.maintenance.metadata-unavailable') ORDER BY alID DESC LIMIT 1) AS reportStatus FROM hosts h "
            . 'JOIN hostMAC m ON m.hmHostID = h.hostID AND m.hmPrimary = 1 '
            . 'WHERE h.hostMaintenanceOnly = 1' . $where . ' ORDER BY h.hostID LIMIT ' . max(1, min(100, $limit))
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return is_array($rows) ? $rows : [];
    }

    /** Release an idle or ended reservation while retaining native audit. */
    public static function releaseMaintenance(User $user, int $id): bool
    {
        $userID = (int)$user->get('id');
        if (!Authorization::can('*', $userID)) {
            throw new \RuntimeException(_('Administrator permission is required.'), 403);
        }
        if ($id < 1 || self::_beforeMaintenanceColumn() || NodeWrites::active()) {
            return false;
        }
        return self::$DB->transaction(static function () use ($user, $userID, $id): bool {
            $host = self::$DB->query(
                'SELECT hostMaintenanceSiteID FROM hosts WHERE hostID = :host AND hostMaintenanceOnly = 1 FOR UPDATE',
                [],
                [':host' => $id]
            )->fetch()->get();
            if (!$host) {
                return false;
            }
            $site = $host['hostMaintenanceSiteID'] === null ? null : (int)$host['hostMaintenanceSiteID'];
            $sites = self::maintenanceSites($userID);
            if (null !== $sites && !in_array($site, $sites, true)) {
                return false;
            }
            $active = self::$DB->query(
                'SELECT taskID FROM tasks WHERE taskHostID = :host AND taskStateID IN (' . self::_liveTaskStates() . ') '
                . 'LIMIT 1 FOR UPDATE',
                [],
                [':host' => $id]
            )->fetch()->get();
            if ($active) {
                throw new \RuntimeException(_('Finish or cancel the live firmware task before releasing the host.'), 409);
            }
            $unresolved = self::_unresolvedMaintenanceCondition();
            if ($unresolved !== '' && self::$DB->query(
                'SELECT taskID FROM tasks WHERE taskHostID = :host AND ' . $unresolved . ' LIMIT 1 FOR UPDATE',
                [],
                [':host' => $id]
            )->fetch()->get()) {
                throw new \RuntimeException(_('The firmware write still needs readback or recovery timeout.'), 409);
            }
            self::recordMaintenance($id, $site, (string)$user->get('name'), 'released');
            self::_removeMaintenance($id);
            return true;
        });
    }

    /** The states of a queued or running task, as an SQL list of integers. */
    private static function _liveTaskStates(): string
    {
        return implode(',', array_map(
            'intval',
            array_merge((array)TaskState::getQueuedStates(), [TaskState::getProgressState()])
        ));
    }

    /**
     * An unreadable table must not look like one with no write to protect.
     *
     * @throws \RuntimeException
     */
    private static function _assertTasksReadable(): void
    {
        if (!DatabaseManager::tableColumns('tasks')) {
            // The empty answer is kept for the life of the scheduler.
            DatabaseManager::forgetTableColumns();
            throw new \RuntimeException(_('The firmware tasks could not be read. Try again.'), 503);
        }
    }

    /**
     * On a web-first upgrade, hold previous grants until the named step
     * gives them a deadline. Neither manual release nor reaping may erase them.
     */
    private static function _unresolvedMaintenanceCondition(): string
    {
        self::_assertTasksReadable();
        if (MaintenanceInventory::hasRecoverySchema()) {
            return 'taskMaintenanceDeadline IS NOT NULL AND taskMaintenanceResult IS NULL';
        }
        return in_array('taskmaintenancegrants', DatabaseManager::tableColumns('tasks'), true)
            ? 'taskMaintenanceGrants IS NOT NULL' : '';
    }

    /** Site administrators must release reservations before deleting the site. */
    public static function assertSitesWithoutMaintenance(array $ids): void
    {
        $ids = self::positiveIntIds($ids);
        if (!$ids || self::_beforeMaintenanceColumn()) {
            return;
        }
        $found = self::$DB->query(
            'SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1 AND hostMaintenanceSiteID IN ('
            . implode(',', $ids) . ') LIMIT 1'
        )->fetch()->get();
        if ($found) {
            throw new \RuntimeException(_('Release the site’s firmware maintenance hosts before deleting it.'), 409);
        }
    }

    /** Delete the disposable identity and its native membership in one transaction. */
    private static function _removeMaintenance(int $id): void
    {
        self::$DB->query('DELETE FROM siteHostMembers WHERE shmHostID = :host', [], [':host' => $id]);
        self::$DB->query('DELETE FROM hostMAC WHERE hmHostID = :host', [], [':host' => $id]);
        self::$DB->query('DELETE FROM hosts WHERE hostID = :host AND hostMaintenanceOnly = 1', [], [':host' => $id]);
    }

    /**
     * Whether this record belongs exclusively to firmware maintenance.
     *
     * @return bool
     */
    public function isMaintenanceOnly(): bool
    {
        $id = (int)$this->get('id');
        if ($id < 1 || self::_beforeMaintenanceColumn()) {
            return false;
        }
        if ($this->maintenanceOnly === null) {
            $row = self::$DB->query(
                'SELECT hostMaintenanceOnly FROM hosts WHERE hostID = :host',
                [],
                [':host' => $id]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            $this->maintenanceOnly = (int)($row['hostMaintenanceOnly'] ?? 0) === 1;
        }
        return $this->maintenanceOnly;
    }

    /**
     * Refuse host-bound writes shared by the API, pages and batch writers.
     *
     * @param array $hostIDs Target host IDs
     *
     * @return void
     */
    public static function assertRegularAssignments(array $hostIDs): void
    {
        $ids = array_filter(array_unique(array_map('intval', $hostIDs)), static function (int $id): bool {
            return $id > 0;
        });
        if (!$ids || self::_beforeMaintenanceColumn()) {
            return;
        }
        $result = self::$DB->query(
            'SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1 AND hostID IN (' . implode(',', $ids) . ') LIMIT 1'
        );
        if ($result->error !== false) {
            throw new \RuntimeException(_('Unable to check whether the host accepts regular assignments.'), 503);
        }
        $fetched = $result->fetch(\PDO::FETCH_ASSOC);
        $found = $fetched->get();
        if ($fetched->error !== false) {
            throw new \RuntimeException(_('Unable to check whether the host accepts regular assignments.'), 503);
        }
        if ($found) {
            throw new \RuntimeException(_('A temporary maintenance host cannot receive a regular assignment.'), 409);
        }
    }

    /**
     * Native tables that cannot assign work or policy to a temporary host.
     *
     * @param string $table Persistent table
     *
     * @return bool
     */
    public static function isRegularAssignmentTable(string $table): bool
    {
        return in_array(
            $table,
            [
                'tasks', 'groupMembers', 'snapinAssoc', 'snapinJobs', 'softwareAssoc',
                'bundleAssoc', 'hostMAC', 'siteHostMembers', 'powerManagement',
                'printerAssoc', 'moduleStatusByHost', 'hostAutoLogOut',
            ],
            true
        );
    }

    /**
     * Reserve a record for an authenticated firmware maintenance request.
     * The caller supplies MACs from the native PXE identity lookup.
     *
     * @param User  $technician Authenticated menu user
     * @param array $macs       Boot MAC first, followed by other observed MACs
     * @param int   $taskType   Native Inventory or Update permission
     *
     * @return self
     */
    public static function reserveMaintenance(
        User $technician,
        array $macs,
        int $taskType = TaskType::FIRMWARE_INVENTORY
    ): self {
        $userID = (int)$technician->get('id');
        if (NodeWrites::active() || '1' !== (string)self::getSetting(self::MAINTENANCE_ENABLED)
            || !$technician->isValid()
            || !in_array($taskType, [TaskType::FIRMWARE_INVENTORY, TaskType::FIRMWARE_UPDATE], true)
            || !Authorization::canTaskType($taskType, $userID)
        ) {
            throw new \RuntimeException(_('Temporary firmware maintenance is unavailable.'), 403);
        }
        $addresses = [];
        foreach ($macs as $value) {
            $mac = new MACAddress($value);
            if (!$mac->isValid()) {
                throw new \InvalidArgumentException(_('A valid boot MAC is required.'), 400);
            }
            $addresses[] = (string)$mac;
        }
        $addresses = array_values(array_unique($addresses));
        if (!$addresses) {
            throw new \InvalidArgumentException(_('A valid boot MAC is required.'), 400);
        }
        return self::$DB->transaction(static function () use ($technician, $userID, $addresses): self {
            $site = null;
            if (SiteScope::sitesInUse()) {
                $site = filter_var(
                    self::getSetting(self::MAINTENANCE_SITE),
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                $found = $site ? self::$DB->query(
                    'SELECT siteID FROM sites WHERE siteID = :site AND siteCatchAll IS NULL FOR UPDATE',
                    [],
                    [':site' => $site]
                )->fetch()->get() : false;
                if (!$found || (!SiteScope::isUnscoped($userID)
                    && !in_array($site, SiteScope::userSiteIDs($userID), true))
                ) {
                    throw new \RuntimeException(_('The firmware maintenance site is unavailable.'), 403);
                }
            }
            self::assertMacsAvailableForMaintenance($addresses);
            $host = new self();
            // Set before the save, so the save reports no new host to webhooks.
            $host->maintenanceOnly = true;
            $host->set('name', 'fw-' . bin2hex(random_bytes(6)));
            if (!$host->save()) {
                throw new \RuntimeException(_('Failed to save the temporary maintenance host.'));
            }
            $hostID = (int)$host->get('id');
            self::$DB->query(
                'UPDATE hosts SET hostMaintenanceOnly = 1, hostMaintenanceSiteID = :site WHERE hostID = :host',
                [],
                [':site' => $site, ':host' => $hostID]
            );
            // Reserve the boot MAC only. The native unique MAC key
            // arbitrates a concurrent reservation or regular registration.
            $wasQuiet = PDODB::$quietDuplicateKey;
            PDODB::$quietDuplicateKey = true;
            try {
                self::$DB->query(
                    "INSERT INTO hostMAC (hmHostID, hmMAC, hmDesc, hmPrimary, hmIgnoreClient) "
                    . "VALUES (:host, :mac, '', 1, 1)",
                    [],
                    [':host' => $hostID, ':mac' => $addresses[0]]
                );
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
                throw new \RuntimeException(_('A host already owns a requested maintenance MAC.'), 409);
            } finally {
                PDODB::$quietDuplicateKey = $wasQuiet;
            }
            if ($site !== null) {
                self::$DB->query(
                    'INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (:site, :host)',
                    [],
                    [':site' => $site, ':host' => $hostID]
                );
            }
            self::recordMaintenance($hostID, $site, (string)$technician->get('name'), 'reserved', $addresses[0]);
            return new self($hostID);
        });
    }

    /**
     * An already owned MAC, including a pending association, is unavailable.
     *
     * @param array $addresses Normalized boot MACs
     *
     * @return void
     */
    private static function assertMacsAvailableForMaintenance(array $addresses): void
    {
        $params = [];
        foreach ($addresses as $index => $address) {
            $params[':mac' . $index] = $address;
        }
        $existing = self::$DB->query(
            'SELECT hmID FROM hostMAC WHERE hmMAC IN (' . implode(',', array_keys($params)) . ') LIMIT 1',
            [],
            $params
        )->fetch()->get();
        if ($existing) {
            throw new \RuntimeException(_('A host already owns a requested maintenance MAC.'), 409);
        }
    }

    /**
     * Record site scope independently of the disposable host row. The one
     * writer of the firmware.maintenance.* audit rows.
     *
     * @param int      $hostID Maintenance host ID
     * @param int|null $site   Recorded site, if scoping is enabled
     * @param string   $actor  Acting account
     * @param string   $event  Lifecycle event
     * @param string   $detail Event details, such as the reserved MAC
     *
     * @return void
     */
    public static function recordMaintenance(
        int $hostID,
        ?int $site,
        string $actor,
        string $event,
        string $detail = ''
    ): void {
        if (!Audit::recordAside([
            'type' => 'firmware.maintenance.' . $event,
            'createdBy' => $actor,
            'subjectType' => 'site',
            'subjectID' => $site ?? 0,
            'subjectLabel' => (string)$hostID,
            'text' => $detail,
        ])) {
            throw new \RuntimeException(_('Failed to record the firmware maintenance event.'));
        }
    }

    /**
     * Remove the temporary hosts that are over, and so release their MACs.
     *
     * A queued or running task with no write grant ends 24 hours after its last
     * check-in, or after it was made. A granted write keeps its own deadline.
     * A host with any other live task is not touched. The others end:
     *  - no task: 24 hours after the reservation;
     *  - a completed task, an update that FOS refused before a write, or a
     *    firmware report: 24 hours after the last task ended. The report is
     *    stored on the host only, so the administrator can read it until then,
     *    or release the host earlier. FOS can also acknowledge a lost checkout
     *    for that time;
     *  - any other canceled, failed or unreported task and no report: at once,
     *    because nothing is left to read.
     * One host that fails does not keep the others.
     *
     * @return void
     *
     * @throws \RuntimeException Names each host that failed, after every host was tried.
     */
    public static function reapEndedMaintenance(): void
    {
        if (NodeWrites::active()
            || !in_array((string)self::getSetting(self::MAINTENANCE_ENABLED), ['0', '1'], true)
        ) {
            return;
        }
        self::_assertTasksReadable();
        $cutoff = self::niceDate(BootToken::NO_REPORT_AGE)->format('Y-m-d H:i:s');
        $recovery = MaintenanceInventory::hasRecoverySchema();
        $now = self::niceDate()->format('Y-m-d H:i:s');
        // No task still holds the host: none is live, and none ended lately
        // with a completion or a report to keep.
        $over = 'hostMaintenanceOnly = 1 '
            . 'AND NOT EXISTS (SELECT 1 FROM tasks t WHERE t.taskHostID = hosts.hostID '
            . 'AND (t.taskStateID IN (' . self::_liveTaskStates() . ') '
            . 'OR (COALESCE(t.taskStateChangedTime, t.taskCreateTime) >= :ended '
            . 'AND (t.taskStateID = ' . (int)TaskState::getCompleteState()
            . ($recovery ? ' OR t.taskMaintenanceResult IS NOT NULL' : '')
            . ' OR (t.taskStateID = ' . (int)TaskState::getFailedState()
            . " AND EXISTS (SELECT 1 FROM auditLog a WHERE a.alSubjectType = 'site' "
            . 'AND a.alSubjectID = COALESCE(hosts.hostMaintenanceSiteID, 0) '
            . 'AND a.alSubjectLabel = CAST(hosts.hostID AS CHAR) '
            . "AND a.alType = 'firmware.maintenance.refused-before-write'))"
            . ' OR EXISTS (SELECT 1 FROM hostFirmware f WHERE f.hfHostID = hosts.hostID))))) '
            . 'AND (hostCreateDate < :created OR EXISTS (SELECT 1 FROM tasks n WHERE n.taskHostID = hosts.hostID))';
        $times = [':ended' => $cutoff, ':created' => $cutoff];
        if ($recovery) {
            $unresolved = 'SELECT 1 FROM tasks w WHERE w.taskHostID = hosts.hostID '
                . 'AND w.taskMaintenanceDeadline IS NOT NULL AND w.taskMaintenanceResult IS NULL';
            $over = '((' . $over . ') AND NOT EXISTS (' . $unresolved . ')) '
                . 'OR (hostMaintenanceOnly = 1 AND EXISTS (' . $unresolved . ' AND w.taskMaintenanceDeadline <= :now) '
                . 'AND NOT EXISTS (' . $unresolved . ' AND w.taskMaintenanceDeadline > :waiting)) '
                . 'OR (hostMaintenanceOnly = 1 AND NOT EXISTS (' . $unresolved . ') '
                . 'AND EXISTS (SELECT 1 FROM tasks i WHERE i.taskHostID = hosts.hostID '
                . 'AND i.taskMaintenanceMode IS NOT NULL AND i.taskMaintenanceGrants IS NULL '
                . 'AND i.taskStateID IN (' . self::_liveTaskStates() . ') '
                . 'AND GREATEST(i.taskCreateTime, COALESCE(i.taskCheckIn, i.taskCreateTime)) < :idle))';
            $times += [':now' => $now, ':waiting' => $now, ':idle' => $cutoff];
        } elseif (($unresolved = self::_unresolvedMaintenanceCondition()) !== '') {
            $over .= ' AND NOT EXISTS (SELECT 1 FROM tasks WHERE taskHostID = hosts.hostID AND ' . $unresolved . ')';
        }
        $rows = self::$DB->query(
            'SELECT hostID FROM hosts WHERE ' . $over . ' ORDER BY hostID LIMIT 100',
            [],
            $times
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $failed = [];
        foreach ((array)$rows as $row) {
            $id = (int)$row['hostID'];
            try {
                self::$DB->transaction(static function () use ($id, $over, $times, $recovery, $now, $cutoff): void {
                    // Both locks in the order of releaseMaintenance(), then
                    // the same test again: a state change waits for this.
                    foreach (['SELECT hostID FROM hosts WHERE hostID', 'SELECT taskID FROM tasks WHERE taskHostID'] as $rows) {
                        self::$DB->query($rows . ' = :host FOR UPDATE', [], [':host' => $id])
                            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                    }
                    $host = self::$DB->query(
                        'SELECT hostMaintenanceSiteID FROM hosts WHERE hostID = :host AND (' . $over . ')',
                        [],
                        [':host' => $id] + $times
                    )->fetch(\PDO::FETCH_ASSOC)->get();
                    if (!$host) {
                        return;
                    }
                    $site = $host['hostMaintenanceSiteID'];
                    if ($recovery) {
                        $reservation = new self($id);
                        $expired = MaintenanceInventory::expireGrantedWrites($reservation, $now);
                        $idle = MaintenanceInventory::expireUnwritten($reservation, $cutoff);
                        if (!$expired && $idle && self::$DB->query(
                            'SELECT hfHostID FROM hostFirmware WHERE hfHostID = :host LIMIT 1',
                            [],
                            [':host' => $id]
                        )->fetch()->get()) {
                            return; // Give the administrator the usual day to read the report.
                        }
                    }
                    self::recordMaintenance($id, $site === null ? null : (int)$site, 'FOG', 'expired');
                    self::_removeMaintenance($id);
                });
            } catch (\Throwable $e) {
                $failed[] = $id . ': ' . $e->getMessage();
            }
        }
        if ($failed) {
            throw new \RuntimeException(implode('; ', $failed));
        }
    }
    /**
     * A host name. `$` also matches before a final newline: add the D modifier
     * for a value that nothing trims first.
     */
    const NAME_PATTERN = "/^[\w!@#$%^()\-'{}\.~]{1,15}$/";
    /**
     * The host table
     *
     * @var string
     */
    protected $databaseTable = 'hosts';
    /**
     * The Host table fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hostID',
        'name' => 'hostName',
        'description' => 'hostDesc',
        'ip' => 'hostIP',
        'imageID' => 'hostImage',
        'building' => 'hostBuilding',
        'createdTime' => 'hostCreateDate',
        'deployed' => 'hostLastDeploy',
        'createdBy' => 'hostCreateBy',
        'useAD' => 'hostUseAD',
        'ADDomain' => 'hostADDomain',
        'ADOU' => 'hostADOU',
        'ADUser' => 'hostADUser',
        'ADPass' => 'hostADPass',
        'ADPassLegacy' => 'hostADPassLegacy',
        'productKey' => 'hostProductKey',
        'printerLevel' => 'hostPrinterLevel',
        'kernelArgs' => 'hostKernelArgs',
        'kernel' => 'hostKernel',
        'kernelDevice' => 'hostDevice',
        'init' => 'hostInit',
        'pending' => 'hostPending',
        'pub_key' => 'hostPubKey',
        'sec_tok' => 'hostSecToken',
        // The token superseded by the most recent rotation. authorize()
        // commits a rotated sec_tok before the client can possibly have
        // received it, so a response lost in flight used to strand the client
        // on a token the server no longer recognized -- an unrecoverable
        // #!ist. Keeping one generation lets that client re-present its old
        // token once and be handed the current one again.
        'prev_sec_tok' => 'hostSecTokenPrev',
        'sec_time' => 'hostSecTime',
        'pingstatus' => 'hostPingCode',
        // WHICH probe produced pingstatus -- 'icmp' or 'tcp', empty when
        // unknown. Separate because pingstatus is an errno and an ICMP echo
        // reply has none; both an echo reply and a completed connect record
        // 0, and only this says which. See schema step 356.
        'pingmethod' => 'hostPingMethod',
        // The two halves of "when was this host last seen". lastping is
        // written by FOGPingHosts whenever the host answered; lastcheckin by
        // FOGClient on every client request. Kept apart on purpose -- see
        // schema step 353. "Last seen" is MAX(the two) and is derived where
        // it is displayed, never stored.
        'lastping' => 'hostLastPing',
        'lastcheckin' => 'hostLastCheckin',
        // The architecture last observed for this host, as a row in
        // `architectures` (schema step 372; it was a free-text column in 369).
        // Stored in iPXE's vocabulary -- not uname's -- so it matches the
        // value the boot decision is made from. NULL until the host PXE boots
        // once, or until someone sets it on the edit form for a host that
        // never will. Advisory either way: IpxeBootMenu still chooses a kernel
        // from the live request, never from here.
        'archID' => 'hostArchID',
        // The Secure Boot ledger, in two halves that are deliberately not
        // one thing (schema steps 376 and 377).
        //
        // sbstate is OBSERVED: what iPXE told us on the last PXE boot, in
        // FOG\Boot\SecureBootState's vocabulary, stamped with the server's
        // own clock. Never editable, in the UI or over the API -- it is a
        // report, not a claim, and Route::$serverOwnedFields refuses a write
        // to either field.
        //
        // sbenrolled and its two companions are ASSERTED: a record that an
        // enrollment happened, which IS editable because a technician with a
        // USB stick is one of the three ways it happens and the only one FOG
        // cannot observe. sbenrollcert is the SHA-256 of what was enrolled,
        // so "does this host trust the certificate I serve today" is
        // answerable rather than inferred from a date.
        //
        // Advisory, both halves. Every value here originates in an
        // unauthenticated boot request or a text box. Nothing reads them as
        // a security control -- see ADR 0029.
        'sbstate' => 'hostSbState',
        'sbstatetime' => 'hostSbStateTime',
        'sbenrolled' => 'hostSbEnrolled',
        'sbenrollcert' => 'hostSbEnrollCert',
        'sbenrollvia' => 'hostSbEnrollVia',
        'biosexit' => 'hostExitBios',
        'efiexit' => 'hostExitEfi',
        'enforce' => 'hostEnforce',
        'token' => 'hostInfoKey',
        'tokenlock' => 'hostInfoLock',
        // Unix time the current token was issued; 0 is no live token.
        'tokenlocktime' => 'hostInfoLockTime',
        // fog-agent binding (schema 416). agentFingerprint is the sha256 of
        // the agent key's SubjectPublicKeyInfo; the rest is what the agent
        // last reported about itself.
        //
        // Since schema 466 these five columns (fingerprint, notAfter,
        // version, updateState, checkin) are a display MIRROR of the seat
        // that wrote most recently. The hostAgents table holds one seat per
        // OS and is the source of truth: authentication reads only
        // hostAgents, and the mirror must never authenticate. \FOG\Agent\Seat
        // is the only deliberate writer; Host::save() rewrites the mirror
        // with whatever the loaded host holds. The host list, export,
        // dashboard and reports keep reading it as is.
        'agentFingerprint' => 'hostAgentFingerprint',
        'agentNotAfter' => 'hostAgentNotAfter',
        'agentVersion' => 'hostAgentVersion',
        'agentDesiredVersion' => 'hostAgentDesiredVersion',
        // The update ring for Latest mode (schema 438): an index into
        // FOG_AGENT_UPDATE_RINGS. Empty means the last ring.
        'agentUpdateRing' => 'hostAgentUpdateRing',
        'agentCheckin' => 'hostAgentCheckin',
        // Whether this host is CONVERGING on its desired version, as
        // opposed to agentVersion which says where it currently is
        // (schema 435). Written only by the agent's own poll and result
        // reports; see \FOG\Agent\Update::STATE_* for the vocabulary.
        'agentUpdateState' => 'hostAgentUpdateState',
        // Whether the legacy client's current key was vouched for: its first
        // handshake came soon after this server deployed the host, or an
        // administrator approved it. Only a vouched key is sent the domain
        // join password (HostnameChanger::json()). Cleared with the key.
        // Last, so a headerless CSV import keeps every older column's slot.
        'sec_vouched' => 'hostSecVouched',
        // The legacy client's failed handshakes (schema 460): since when, the
        // code it was answered with, how many in a row, and the address the
        // last one came from. Written only by recordAuthFailure() and
        // clearAuthFailure() below. Appended after sec_vouched for the same
        // CSV reason.
        'authFailSince' => 'hostAuthFailSince',
        'authFailCode' => 'hostAuthFailCode',
        'authFailCount' => 'hostAuthFailCount',
        'authFailIP' => 'hostAuthFailIP',
        // '' (Assigned) or 'exclusive'; see FOG\Agent\SoftwareSet::LEVELS.
        // Per host, never a group grant. Last, because the CSV import reads
        // this map positionally: a file exported before it existed must
        // still line up.
        'softwareLevel' => 'hostSoftwareLevel',
        // The hardware model of the host (schema 571, #2651, ADR 0056). NULL
        // is no model. Inventory sets it for a host whose Manual flag is 0.
        // save() sets the flag when a caller changes the model without
        // setting the flag. Appended last for the CSV reason above.
        'hardwareModelID' => 'hostHardwareModelID',
        'hardwareModelManual' => 'hostHardwareModelManual',
        // The network scope whose site nodes serve the host (#2959). NULL
        // uses the host's address. Appended last for the CSV reason above.
        'siteScopeID' => 'hostSiteScopeID'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * The fields stored sealed (#3156).
     *
     * @var array
     */
    protected $sealedFields = [
        'ADPass',
        'ADPassLegacy',
        'productKey',
        'pub_key',
        'sec_tok',
        'prev_sec_tok'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'mac',
        'primac',
        'imagename',
        'groups',
        'hostalo',
        'optimalStorageNode',
        'printers',
        'snapins',
        // Named 'softwares', not 'software': assocSetter() pluralizes the
        // alter item it is given as "{$alterItem}s", so save()'s
        // assocSetter('Software', 'software') diffs against this exact key.
        // See appendSoftwareSequence() and loadSoftwares() below.
        'softwares',
        // The bundles the host grants (#2707); save()'s
        // assocSetter('Bundle', 'bundle') diffs against this exact key.
        'bundles',
        'modules',
        'inventory',
        'task',
        'snapinjob',
        'users',
        'fingerprint',
        'powermanagementtasks',
        'arch'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'MACAddressAssociation' => [
            'hostID',
            'id',
            'primac',
            ['primary' => 1]
        ],
        'Image' => [
            'id',
            'imageID',
            'imagename'
        ],
        'HostAutoLogout' => [
            'hostID',
            'id',
            'hostalo'
        ],
        'Inventory' => [
            'hostID',
            'id',
            'inventory'
        ]
        // No 'Architecture' entry, deliberately -- see loadArch() below.
    ];

    private const LIST_FROM = " FROM `%s`
        LEFT OUTER JOIN `images`
        ON `hosts`.`hostImage` = `images`.`imageID`
        LEFT JOIN `hostMAC`
        ON `hosts`.`hostID` = `hostMAC`.`hmHostID`
        AND `hostMAC`.`hmPrimary` = '1'";

    public const ASSET_JOINS = "
        LEFT JOIN `hardwareModels`
        ON `hosts`.`hostHardwareModelID` = `hardwareModels`.`hwmID`
        LEFT JOIN `inventory`
        ON `hosts`.`hostID` = `inventory`.`iHostID`";

    protected $sqlQueryStr = 'SELECT `%s`' . self::LIST_FROM . ' %s %s %s';
    protected $sqlFilterStr = 'SELECT COUNT(`%s`)' . self::LIST_FROM . ' %s';
    protected $sqlTotalStr = 'SELECT COUNT(`%s`)' . self::LIST_FROM;

    /**
     * Joined asset fields shared by the host list and export. Inventory's
     * unique host key and the model primary key keep these joins one-to-one.
     *
     * @var array<string, string>
     */
    public const ASSET_COLUMNS = [
        'hardwareModel' => 'hwmName',
        'otherTag1' => 'iOtherTag',
        'otherTag2' => 'iOtherTag1',
    ];

    /**
     * Allowlist the asset columns that a management grid shows, filters or
     * sorts on.
     *
     * A hidden column counts when a Filter rule, its own search or the sort
     * uses it. The query skips a rule on a column it does not have, so the
     * grid would list every host as if they all matched.
     *
     * @param array $request the DataTables request
     *
     * @return array list of DataTables column definitions
     */
    public static function assetGridColumns(array $request): array
    {
        $used = [];
        $rules = (array)($request['searchBuilder'] ?? []);
        array_walk_recursive($rules, static function ($value, $name) use (&$used) {
            if ('origData' === $name) {
                $used[(string)$value] = true;
            }
        });
        $sorted = [];
        foreach ((array)($request['order'] ?? []) as $order) {
            $sorted[(int)($order['column'] ?? -1)] = true;
        }
        $columns = [];
        foreach ((array)($request['columns'] ?? []) as $index => $column) {
            $key = $column['data'] ?? null;
            $search = $column['search']['value'] ?? '';
            if (is_string($key)
                && isset(self::ASSET_COLUMNS[$key])
                && (($column['globalSearch'] ?? '') === 'true'
                    || (is_string($search) && '' !== $search)
                    || isset($used[$key])
                    || isset($sorted[$index]))
            ) {
                $columns[$key] = ['db' => self::ASSET_COLUMNS[$key], 'dt' => $key];
            }
        }
        return array_values($columns);
    }

    /**
     * Insert trusted joins before the WHERE placeholder in the grid templates.
     *
     * @return array{string, string}
     */
    public static function assetGridQueries(string $rows, string $count, string $hostJoin = ''): array
    {
        $join = $hostJoin . self::ASSET_JOINS . ' ';
        return [
            preg_replace('/(?=%s\s+%s\s+%s\s*$)/', $join, $rows, 1),
            substr_replace($count, $join, strrpos($count, '%s'), 0),
        ];
    }

    /**
     * Query templates for the management list and export. The total count
     * uses the base query because it has no asset filters.
     *
     * @return array{string, string}
     */
    public static function assetListQueries(): array
    {
        $from = self::LIST_FROM . self::ASSET_JOINS;
        return [
            'SELECT `%s`' . $from . ' %s %s %s',
            'SELECT COUNT(`%s`)' . $from . ' %s',
        ];
    }
    /**
     * Whether a MAC stays with the host that has it. See keepMacOwners().
     *
     * @var bool
     */
    private $_keepMacOwners = false;
    /**
     * The MACs the last write left out. See keptMacs().
     *
     * @var array
     */
    private $_keptMacs = [];
    /**
     * The rows that show that a request uses a host, besides the one that
     * made it: table => [host column, key column]. See removeHalfMade().
     */
    private const USED_BY = [
        'hostMAC' => ['hmHostID', 'hmMAC'],
        'inventory' => ['iHostID', 'iID'],
        'tasks' => ['taskHostID', 'taskID'],
        'agentEnrollment' => ['aeHostID', 'aeID'],
        'groupMembers' => ['gmHostID', 'gmGroupID']
    ];
    /**
     * The rows of USED_BY that this object wrote: table => keys.
     *
     * @var array
     */
    private $_ownRows = [];
    /**
     * Whether removeHalfMade() left the host. See isKeptHalfMade().
     *
     * @var bool
     */
    private $_keptHalfMade = false;
    /**
     * What resolveStorageTarget() answers to one question, by _targetKey(), when
     * it was asked before the rows were locked.
     *
     * @var array<string, array>
     */
    private $_storageTargets = [];
    /**
     * Display val storage
     *
     * @var array
     */
    /**
     * ALO time val, keyed by host id
     *
     * @var array
     */
    private static $_hostalo = [];
    /**
     * The columns a host's own client request writes: "it just reached us".
     *
     * Shared by the legacy FOG Client (FOGClient::__construct()) and the
     * fog-agent poll (Route::agentPoll()), so both mark the host alive the
     * same way. The caller adds its own check-in clock.
     *
     * pingstatus is reset to 0 because the client just spoke to us, so by
     * definition the host is up.
     *
     * pingmethod is left alone. The host page labels lastping with it, and
     * lastping is still the pinger's real probe, so clearing it on a check-in
     * would drop a true label.
     *
     * Deliberately NOT stamping lastping. A check-in says the client is
     * alive and can reach the server, which is a different fact from
     * "FOGPingHosts could open a socket to it", and keeping the two apart is
     * the entire point of having two columns (schema step 353).
     *
     * ip is the address this request arrived FROM, which is the only address
     * anything here knows to be real -- the client never tells us its IP and
     * does not need to, so this costs no protocol change and no client
     * release. REMOTE_ADDR only: X-Forwarded-For is caller-supplied and would
     * let anything that can reach this endpoint write any address it liked
     * into a field the pinger acts on.
     *
     * It is written on every check-in rather than once, because its whole
     * value is being recent: a DHCP lease moves, and a stored address that is
     * not refreshed is how a ping ends up answered by whatever holds the
     * lease now. PingHosts does not trust it on age alone either -- it
     * confirms the MAC answering there is one this host registers before
     * believing the reply. See Ping::identityMatches().
     *
     * @return array Friendly field names => values, for HostManager::update().
     */
    public static function checkinFields()
    {
        $fields = ['pingstatus' => 0];
        $peer = filter_var(
            trim((string)($_SERVER['REMOTE_ADDR'] ?? '')),
            FILTER_VALIDATE_IP
        );
        if (false !== $peer) {
            $fields['ip'] = $peer;
        }
        return $fields;
    }
    /**
     * Set value to key
     *
     * @param string $key   the key to set to
     * @param mixed  $value the value to set
     *
     * @throws Exception
     * @return object
     */
    public function set($key, $value)
    {
        $key = $this->key($key);
        switch ($key) {
            case 'mac':
                if (!($value instanceof MACAddress)) {
                    $value = new MACAddress($value);
                    $value = $value->__toString();
                }
                break;
            case 'snapinjob':
                if (!($value instanceof SnapinJob)) {
                    $value = new SnapinJob($value);
                }
                break;
            case 'task':
                if (!($value instanceof Task)) {
                    $value = new Task($value);
                }
        }
        return parent::set($key, $value);
    }
    /**
     * Removes the item from the database
     *
     * @param string $key the key to remove
     *
     * @throws Exception
     * @return bool|object
     */
    public function destroy($key = 'id')
    {
        $key = $key ?: 'id';
        if (!$this->key($key) || !isset($this->databaseFields[$key])) {
            return false;
        }
        $value = $this->get($key);
        if (null === $value || '' === $value || ('id' === $key && (int)$value < 1)) {
            return false;
        }
        Route::asValue(static function () use ($key, $value) {
            Route::deletemass('host', [$key => [$value]]);
        });
        return $this;
    }
    /**
     * Checks the hardware model of this save, and pins a changed one.
     *
     * Here and not only on the page, because the REST API sets fields
     * directly. A blank id means no model. Any other value must name a model
     * that exists: the caller gets a 400, not a foreign key error. A model
     * that changes in this save, with no Manual flag set in the same save, is
     * a person's choice, so the flag is set and inventory leaves the host
     * alone from then on (ADR 0056 D6). A caller that sends the flag with the
     * model, such as {"hardwareModelID": null, "hardwareModelManual": 0},
     * decides the flag itself.
     *
     * @throws \InvalidArgumentException with code 400 for a model that does
     *                                   not exist
     *
     * @return void
     */
    private function _prepareHardwareModel()
    {
        if (!$this->isDirty('hardwareModelID')) {
            return;
        }
        $value = $this->data['hardwareModelID'] ?? null;
        if ('' === $value || '0' === $value || 0 === $value) {
            $this->set('hardwareModelID', null);
            $value = null;
        }
        if (null !== $value) {
            // A boolean is no id: filter_var(true, FILTER_VALIDATE_INT) is 1.
            $id = is_bool($value) ? false : filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $found = 0;
            if (false !== $id) {
                $q = self::$DB->link()->prepare(
                    'SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = ?'
                );
                $q->execute([$id]);
                $found = (int)$q->fetchColumn();
                $q->closeCursor();
            }
            if (!$found) {
                throw new \InvalidArgumentException(
                    _('The hardware model does not exist.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
        $old = $this->original['hardwareModelID'] ?? null;
        if ((string)$old !== (string)$value
            && !$this->isDirty('hardwareModelManual')
        ) {
            $this->set('hardwareModelManual', 1);
        }
    }
    /**
     * Validates the site scope pin before a save (#2959).
     *
     * @throws \InvalidArgumentException with code 400 for a scope that does
     *                                   not exist
     *
     * @return void
     */
    private function _prepareSiteScope()
    {
        if (!$this->isDirty('siteScopeID')) {
            return;
        }
        if (null === self::siteScopeResolve($this->data['siteScopeID'] ?? null)) {
            $this->set('siteScopeID', null);
        }
    }
    /**
     * A site scope pin, as `hostSiteScopeID` stores it (#2959).
     *
     * An empty value ('', '0', 0, null) is no pin. Any other value must name
     * an existing network scope, enabled or not: site-only scopes are stored
     * disabled. The foreign key refuses a missing scope too, but this answers
     * with a 400 and a plain message. Static because the host mass edit writes
     * the column with no save().
     *
     * @param mixed $value the posted or set value
     *
     * @throws \InvalidArgumentException with code 400 for a scope that does
     *                                   not exist
     *
     * @return int|null
     */
    public static function siteScopeResolve($value): ?int
    {
        if (null === $value || '' === $value || '0' === $value || 0 === $value) {
            return null;
        }
        // A boolean is no id: filter_var(true, FILTER_VALIDATE_INT) is 1.
        $id = is_bool($value) ? false : filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $found = 0;
        if (false !== $id) {
            $q = self::$DB->link()->prepare(
                'SELECT COUNT(*) FROM `networkScopes` WHERE `nsID` = ?'
            );
            $q->execute([$id]);
            $found = (int)$q->fetchColumn();
            $q->closeCursor();
        }
        if (!$found) {
            throw new \InvalidArgumentException(
                _('The network scope does not exist.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }

        return $id;
    }
    /**
     * Stores data into the database
     *
     * @return bool|object
     */
    public function save()
    {
        // The primary MAC is checked before the host row is written.
        $macs = array_key_exists('mac', $this->data) ? [$this->get('mac')] : [];
        return self::withUnreservedMacs($macs, function () {
            return $this->_saveRegistered();
        });
    }

    /** Store an ordinary host and its native associations. */
    private function _saveRegistered()
    {
        if ($this->isMaintenanceOnly()) {
            throw new \RuntimeException(_('A temporary maintenance host cannot be edited.'), 409);
        }
        if (!$this->isHostnameSafe()) {
            throw new \Exception(
                _('Invalid hostname; must be 1-15 of these characters: ')
                . 'a-z 0-9 ! @ # $ % ^ ( ) - \' { } . ~ _'
            );
        }
        $this->_prepareHardwareModel();
        $this->_prepareSiteScope();
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        $isNew = (int)$this->get('id') < 1;
        if (!parent::save()) {
            return false;
        }
        if ($isNew) {
            // Written below.
            $this->_ownRows['groupMembers'] = (array)($this->data['groups'] ?? []);
        }
        if ($this->_keepMacOwners) {
            if (!$this->_saveUnheldPrimary($isNew)) {
                return false;
            }
        } elseif (array_key_exists('mac', $this->data)) {
            // A failed primary MAC write is a failed save, as the host row's
            // is above: a caller must not report a host with no primary MAC
            // as registered (#2968). The host row itself stays written.
            $primarySaved = (new MACAddressAssociation())
                ->set('mac', $this->get('mac'))
                ->set('primary', '1')
                ->set('hostID', $this->get('id'))
                ->save();
            if (!$primarySaved) {
                return false;
            }
        }
        if (array_key_exists('powermanagementtasks', $this->data)) {
            $find = ['hostID' => $this->get('id')];
            $DBPowerManagementIDs = Route::getIds(
                'powermanagement',
                $find
            );
            // Remove what THIS object dropped from the list it first read,
            // not whatever the table holds beyond the list: a task another
            // writer added after the read is not in the baseline and stays.
            // No baseline (a new object, or one built from an array) keeps
            // the whole-list diff. See assocSetter().
            $pmList = array_map('intval', (array)$this->get('powermanagementtasks'));
            $RemovePowerManagementIDs = array_key_exists(
                'powermanagementtasks',
                $this->assocBaseline
            )
                ? array_intersect(
                    array_diff(
                        array_map(
                            'intval',
                            (array)$this->assocBaseline['powermanagementtasks']
                        ),
                        $pmList
                    ),
                    array_map('intval', (array)$DBPowerManagementIDs)
                )
                : array_diff(
                    (array)$DBPowerManagementIDs,
                    (array)$this->get('powermanagementtasks')
                );
            $this->assocBaseline['powermanagementtasks'] = $pmList;
            if (count($RemovePowerManagementIDs)) {
                Route::deletemass(
                    'powermanagement',
                    [
                        'hostID' => $this->get('id'),
                        'id'=> $RemovePowerManagementIDs
                    ]
                );
                $DBPowerManagementIDs = Route::getIds(
                    'powermanagement',
                    $find
                );
                unset($RemovePowerManagementIDs);
            }
            $objNeeded = false;
            unset($DBPowerManagementIDs, $RemovePowerManagementIDs);
        }
        // The stale/blank snapin id filter that used to sit here (8e31b5cf0)
        // now lives in assocSetter(), where it guards every relation instead
        // of this one. Filtering at a single caller was the original mistake:
        // it left the other assocSetter() call sites able to persist an id-0
        // row, and the isLoaded() gate it needed in order to run at all is
        // what poisoned assocSetter into wiping the host's snapins (PR #906).
        // An explicit OFF row must survive a save that did not ask to clear
        // it. ADR 0038: only a HOST may say a module is off, and that is the
        // one statement a group grant cannot overrule -- so losing it
        // silently switches a module back on across a fleet.
        //
        // assocSetter deletes ($cur - $items), where $cur is every row in
        // moduleStatusByHost and $items is get('modules'). loadModules()
        // filters to state 1, so an OFF row is in $cur and never in $items:
        // the two sides of the diff are not reading the same set, and every
        // save that touches modules at all would drop it. Union the OFF ids
        // into the diff set so they appear on both sides and neither insert
        // nor delete fires for them.
        //
        // The consequence, stated because it is a real limit rather than an
        // oversight: a caller that lists `modules` cannot turn an OFF module
        // back ON, because the row already exists and assocSetter only ever
        // inserts or deletes. Clearing an OFF is the host Modules tab's job
        // (Host::setModuleState()), which writes msState directly. That
        // fails closed, which is the direction this rule wants.
        if ($this->isDirty('modules')) {
            $off = self::statedModuleIDs($this->get('id'), 0);
            if (count($off)) {
                $this->set(
                    'modules',
                    array_values(
                        array_unique(
                            array_merge(
                                (array)$this->get('modules'),
                                $off
                            )
                        )
                    )
                );
            }
        }
        $this
            ->assocSetter('Group', 'group')
            ->assocSetter('Module', 'module')
            ->assocSetter('Printer', 'printer')
            ->assocSetter('Snapin', 'snapin')
            ->assocSetter('Software', 'software')
            ->assocSetter('Bundle', 'bundle');
        // assocSetter inserts new snapin associations with sequence 0; give
        // any unsequenced rows a run-order value after the existing ones so
        // newly added snapins land at the end rather than jumping to front.
        // isDirty(), not isPopulated(): matches assocSetter()'s own gate --
        // there's nothing new to sequence if the caller never touched
        // snapins, even if something else in the request read them.
        if ($this->isDirty('snapins')) {
            self::appendSnapinSequence($this->get('id'));
        }
        // Same reasoning as the snapin sequence above, for software's
        // swaSequence. isDirty('softwares') because assocSetter() diffs
        // against 'softwares' (the pluralized alter item), not 'software'.
        if ($this->isDirty('softwares')) {
            self::appendSoftwareSequence($this->get('id'));
        }
        // The same, for a bundle grant's baSequence (#2707).
        if ($this->isDirty('bundles')) {
            self::appendBundleSequence($this->get('id'));
        }
        // Safety net: never leave the host with MAC rows but no primary MAC.
        // The primac join requires hmPrimary='1', so a host with no primary
        // MAC cannot be loaded and becomes un-editable via the API/GUI. If an
        // update (e.g. replacing the MAC set) removed the former primary,
        // promote the first remaining approved (non-pending) MAC so the host
        // stays reachable.
        $hostID = $this->get('id');
        if ($hostID) {
            $primaryMacs = Route::getIds(
                'macaddressassociation',
                ['hostID' => $hostID, 'primary' => '1'],
                'mac'
            );
            if (count((array)$primaryMacs) < 1) {
                $approvedMacs = Route::getIds(
                    'macaddressassociation',
                    ['hostID' => $hostID, 'pending' => '0'],
                    'mac'
                );
                if (count((array)$approvedMacs) > 0) {
                    (new MACAddressAssociationManager())
                        ->update(
                            [
                                'hostID' => $hostID,
                                'mac' => array_shift($approvedMacs)
                            ],
                            '',
                            ['primary' => '1']
                        );
                }
            }
        }
        return $this->load();
    }
    /**
     * Records a failed legacy-client handshake against this host.
     *
     * A targeted UPDATE of the four columns, never save(). authorize() can
     * throw after it has set() a rotated token on this object, and a save()
     * here would commit that token while the client still holds the old one.
     *
     * The count is incremented in SQL, so two concurrent failures both count.
     * hostAuthFailSince keeps the first failure of the run: the IFNULL makes
     * it independent of the order MySQL applies the SET list in.
     *
     * @param string $code 'ist' (token mismatch) or 'dec' (undecryptable key)
     *
     * @return void
     */
    public function recordAuthFailure($code)
    {
        // No code is no failure to report: a row with an empty Problem cell
        // tells an admin nothing.
        if (!$this->get('id') || '' === (string)$code) {
            return;
        }
        self::$DB->query(
            'UPDATE `hosts` SET '
            . '`hostAuthFailSince` = IFNULL(`hostAuthFailSince`, :since), '
            . '`hostAuthFailCode` = :code, '
            . '`hostAuthFailCount` = `hostAuthFailCount` + 1, '
            . '`hostAuthFailIP` = :ip '
            . 'WHERE `hostID` = :id',
            [],
            [
                ':since' => self::niceDate()->format('Y-m-d H:i:s'),
                ':code' => substr((string)$code, 0, 8),
                ':ip' => substr((string)self::$remoteaddr, 0, 45),
                ':id' => (int)$this->get('id')
            ]
        );
    }
    /**
     * Clears the failure record after a successful handshake.
     *
     * Skipped when there is nothing to clear, so a healthy check-in costs no
     * extra write. Reads the value loaded with this request's host.
     *
     * save() writes every mapped field, these four included, so a host
     * object loaded before a failure or a clear and saved after it puts the
     * old values back. That is the same for every server-owned column on
     * this model. It heals by itself: the record is advisory, and the
     * client's next successful handshake, at most one key lifetime away,
     * reads a non-zero count and clears it again.
     *
     * @return void
     */
    public function clearAuthFailure()
    {
        if (!$this->get('id') || (int)$this->get('authFailCount') < 1) {
            return;
        }
        self::$DB->query(
            'UPDATE `hosts` SET '
            . '`hostAuthFailSince` = NULL, '
            . "`hostAuthFailCode` = '', "
            . '`hostAuthFailCount` = 0, '
            . "`hostAuthFailIP` = '' "
            . 'WHERE `hostID` = :id',
            [],
            [':id' => (int)$this->get('id')]
        );
    }
    /**
     * Defines if the host is valid
     *
     * @return bool
     */
    public function isValid()
    {
        return parent::isValid() && $this->isHostnameSafe();
    }
    /**
     * Tells us if the hostname is safe to use
     *
     * @param string $hostname the hostname to test
     *
     * @return bool
     */
    public function isHostnameSafe($hostname = '')
    {
        if (empty($hostname)) {
            $hostname = $this->get('name');
        }
        return (bool)preg_match(self::NAME_PATTERN, $hostname);
    }
    /**
     * Returns if the printer is the default
     *
     * @param int $printerid the printer id to test
     *
     * @return bool
     */
    public function getDefault($printerid)
    {
        return Route::getCount(
            'printerassociation',
            [
                'hostID' => $this->get('id'),
                'printerID' => $printerid,
                'isDefault' => 1
            ]
        ) > 0;
    }
    /**
     * Updates the default printer
     *
     * @param int   $printerid the printer id to update
     *
     * @return object
     */
    public function updateDefault($printerid)
    {
        $printers = array_diff(
            $this->get('printers'),
            [$printerid]
        );
        (new PrinterAssociationManager())
            ->update(
                [
                    'printerID' => $printers,
                    'hostID' => $this->get('id'),
                    'isDefault' => 1
                ],
                '',
                ['isDefault' => 0]
            );
        if ($printerid) {
            (new PrinterAssociationManager())
                ->update(
                    [
                        'printerID' => $printerid,
                        // Schema 426 made paIsDefault a tinyint(1). The
                        // empty string this used to also match was the
                        // 1.5-origin varchar's "never set", and the upgrade
                        // normalizes it to 0.
                        'hostID' => $this->get('id'),
                        'isDefault' => 0
                    ],
                    '',
                    ['isDefault' => 1]
                );
        }
        return $this;
    }
    /**
     * Sets this hosts alo time (or default to global if needed
     *
     * @return void
     */
    private function _setAlo()
    {
        $id = (int)$this->get('id');
        // array_key_exists, not !empty: a host whose auto logout is legitimately
        // 0 must still cache, or every read re-queries.
        if (array_key_exists($id, self::$_hostalo)) {
            return;
        }
        self::$_hostalo[$id] = (
            $this->get('hostalo')->get('time') ?:
            self::getSetting('FOG_CLIENT_AUTOLOGOFF_MIN')
        );
    }
    /**
     * Gets the auto logout time
     *
     * @return int
     */
    public function getAlo()
    {
        $this->_setAlo();
        return self::$_hostalo[(int)$this->get('id')];
    }
    /**
     * Sets the auto logout time
     *
     * @param int $time the time to set
     *
     * @return object
     */
    public function setAlo($time)
    {
        // The write invalidates this host's cached read, so a save and a
        // getAlo() in the same request agree.
        unset(self::$_hostalo[(int)$this->get('id')]);
        return $this->get('hostalo')
            ->set('hostID', $this->get('id'))
            ->set('time', $time)
            ->save();
    }
    /**
     * Loads the mac additional field
     *
     * @return void
     */
    protected function loadMac()
    {
        $mac = new MACAddress($this->get('primac'));
        $this->set('mac', $mac);
    }
    /**
     * Loads the arch additional field
     *
     * A lazy load rather than a databaseFieldClassRelationships entry, which
     * is what it was and what did not work. buildQuery() keys its JOIN map by
     * lowercase class name, one slot per class. Host relates to Image, Image
     * relates to Architecture, and Image is declared first -- so Image's
     * nested join claimed the single 'architecture' slot and Host's own join
     * off hosts.hostArchID was skipped by the array_key_exists() guard:
     *
     *   LEFT OUTER JOIN `architectures`
     *     ON `architectures`.`archID` = `images`.`imageArchID`
     *
     * Reordering the map only moves the problem, because SELECT
     * `architectures`.* returns ONE row per result row either way -- the join
     * shape cannot carry a host's architecture and its image's at the same
     * time without an alias, which the builder has no way to express.
     *
     * The visible cost was not the undefined-method fatal that led here. It
     * was that $this->get('arch') silently answered with the IMAGE's
     * architecture, so the image/host compatibility guard in getImageMemberFromHostID()
     * compared the image against itself and could never fire: a host recorded
     * as arm64 running an i386 image read as i386 on both sides.
     *
     * @return void
     */
    protected function loadArch()
    {
        $arch = new Architecture($this->get('archID'));
        $this->set('arch', $arch);
    }
    /**
     * Loads any groups this host is in
     *
     * @return void
     */
    protected function loadGroups()
    {
        $find = ['hostID' => $this->get('id')];
        $groups = Route::getIds(
            'groupassociation',
            $find,
            'groupID'
        );
        $this->set('groups', (array)$groups);
    }
    /**
     * Loads any printers those host has
     *
     * @return void
     */
    protected function loadPrinters()
    {
        $find = ['hostID' => $this->get('id')];
        $printers = Route::getIds(
            'printerassociation',
            $find,
            'printerID'
        );
        $this->set('printers', (array)$printers);
    }
    /**
     * Loads any snapins this host has
     *
     * @return void
     */
    protected function loadSnapins()
    {
        $find = ['hostID' => $this->get('id')];
        $snapins = Route::getIds(
            'snapinassociation',
            $find,
            'snapinID',
            'AND',
            'sequence'
        );
        $this->set('snapins', (array)$snapins);
    }
    /**
     * Loads any software directly assigned to this host, in run order.
     *
     * Mirrors loadSnapins(); the field is 'softwares' rather than
     * 'software' -- see the additionalFields comment above for why.
     *
     * @return void
     */
    protected function loadSoftwares()
    {
        $find = ['hostID' => $this->get('id')];
        $software = Route::getIds(
            'softwareassociation',
            $find,
            'softwareID',
            'AND',
            'sequence'
        );
        $this->set('softwares', (array)$software);
    }
    /**
     * Loads the bundles this host grants, in run order (#2707).
     *
     * Mirrors loadSoftwares().
     *
     * @return void
     */
    protected function loadBundles()
    {
        $bundles = Route::getIds(
            'bundleassociation',
            ['hostID' => $this->get('id')],
            'bundleID',
            'AND',
            'sequence'
        );
        $this->set('bundles', (array)$bundles);
    }
    /**
     * Loads the modules this host itself has turned ON.
     *
     * HOST-DIRECT, NOT RESOLVED, and that is the whole point. This is the
     * value the edit surfaces diff against -- Route's host update arm
     * computes its add/remove lists from it, and the host page's module tab
     * ticks it. If it returned the group-granted modules too, saving either
     * of those would write a host row for every grant, turning a grant back
     * into a copy: exactly what ADR 0038 exists to stop. What the client
     * gets is resolvedModules().
     *
     * The `state` filter is new and changes nothing today. Every row in
     * `moduleStatusByHost` on every existing install carries state 1,
     * because the only writer -- FOGController::addRemItem() -- hardcodes
     * it. A row meaning OFF is the new thing, and this is what keeps it out
     * of the ON list once something writes one.
     *
     * @return void
     */
    protected function loadModules()
    {
        $find = ['hostID' => $this->get('id'), 'state' => 1];
        $modules = Route::getIds(
            'moduleassociation',
            $find,
            'moduleID'
        );
        $this->set('modules', (array)$modules);
    }
    /**
     * The modules actually enabled on this host, grants included.
     *
     * ADR 0038: a group GRANTS a module. What a host ends up with is this
     * host's own ON rows, plus every module granted by a group it is in,
     * minus anything this host has explicitly turned OFF. The reasoning for
     * the three tiers lives on Resolver::resolveModules(); this is the
     * accessor the client protocol reads.
     *
     * NOT a loadX() pseudo-field. Those are cached on the object and the
     * edit surfaces diff against them, and a value that changes when someone
     * edits a GROUP has no business being cached on a host or being written
     * back. Kept as an explicit call so every caller is visibly asking for
     * the resolved answer rather than picking it up by accident.
     *
     * @return array module ids, ascending
     * @throws \RuntimeException on any query failure
     */
    public function resolvedModules()
    {
        $id = (int)$this->get('id');
        if ($id < 1) {
            return [];
        }
        $resolved = Resolver::resolveModules([$id]);

        return (array)($resolved[$id] ?? []);
    }
    /**
     * Loads any powermanagement tasks this host has
     *
     * @return void
     */
    protected function loadPowermanagementtasks()
    {
        $find = ['hostID' => $this->get('id')];
        $pms = Route::getIds(
            'powermanagement',
            $find
        );
        $this->set('powermanagementtasks', (array)$pms);
    }
    /**
     * Loads any users have logged in
     *
     * @return void
     */
    protected function loadUsers()
    {
        $find = ['hostID' => $this->get('id')];
        $users = Route::getIds(
            'usertracking',
            $find
        );
        $this->set('users', (array)$users);
    }
    /**
     * Loads the current snapin job
     *
     * @return void
     */
    protected function loadSnapinjob()
    {
        $find = ['hostID' => $this->get('id')];
        $find['stateID'] = self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
        $snapinjobs = Route::getIds(
            'snapinjob',
            $find,
            'id',
            'AND',
            'id'
        );
        $sjID = array_shift($snapinjobs);
        $this->set('snapinjob', new SnapinJob($sjID));
    }
    /**
     * Loads the current task
     *
     * @return void
     */
    protected function loadTask()
    {
        $taskIDs = $this->activeTaskIDs();
        $this->set('task', array_shift($taskIDs));
    }
    /**
     * Makes one active task the current task of this host.
     *
     * A host can have two active tasks, and loadTask() takes the first one. A
     * client that names its task works on that one, and everything that reads
     * get('task') after this does too (#4576). The ID is compared with the
     * IDs of this host only, so it reaches no task of another host.
     *
     * @param string $id the ID as the client posted it
     *
     * @return bool false when it is no active task of this host
     */
    public function useTask($id)
    {
        if (!in_array((string)$id, array_map('strval', $this->activeTaskIDs()), true)) {
            return false;
        }
        $this->set('task', (int)$id);
        return $this->get('task')->isValid();
    }
    /**
     * Makes the active task that holds a report token the current task of this
     * host (#4576). The token is the secret of one task, so it names the task.
     *
     * @param string $hash the sha256 of the token that the client posted
     *
     * @return bool false when no active task of this host holds it
     */
    public function useTaskOfReportHash($hash)
    {
        foreach ($this->activeTaskIDs() as $id) {
            $stored = (string)(new Task($id))->get('reportTokenHash');
            // An empty hash means that the task was given no token.
            if ('' !== $stored && hash_equals($stored, (string)$hash)) {
                return $this->useTask($id);
            }
        }
        return false;
    }
    /**
     * The active tasks of this host. A posted type of up or down leaves only
     * the captures or the deploys.
     *
     * @return array
     */
    public function activeTaskIDs()
    {
        $find['hostID'] = $this->get('id');
        $find['stateID'] = self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
        $types = [
            'up',
            'down'
        ];
        $type = filter_input(INPUT_POST, 'type');
        if (!$type) {
            $type = filter_input(INPUT_GET, 'type');
        }
        $type = trim($type);
        if (in_array($type, $types)) {
            if ($type === 'up') {
                $find['typeID'] = TaskType::captureIDs();
            } else {
                $find['typeID'] = TaskType::deployIDs();
            }
        }
        return (array)Route::getIds(
            'task',
            $find
        );
    }
    /**
     * The task that runs on this host in FOS now (#4696).
     *
     * A cancel does not stop it: the computer goes on with the wipe or the
     * firmware update. Every active task is read, because the running one can
     * be the second one. A checked-in task still waits, for example for the
     * firmware window. A snapin task and a Wake-up do not run in FOS.
     *
     * @return Task|null
     */
    private function _runningFosTask(): ?Task
    {
        $ids = self::runningFosTaskIDs([(int)$this->get('id')]);
        return $ids ? new Task($ids[0]) : null;
    }
    /**
     * The tasks that run on these hosts in FOS now, as _runningFosTask() says.
     * TaskConflicts lists them too, so both follow one rule.
     *
     * @param int[] $hostIDs The hosts.
     *
     * @return int[]
     */
    public static function runningFosTaskIDs(array $hostIDs): array
    {
        // Not activeTaskIDs(): a `type` in the request narrows that list.
        $ids = self::positiveIntIds((array)Route::getIds(
            'task',
            ['hostID' => $hostIDs, 'stateID' => self::getProgressState()]
        ));
        return array_values(array_filter($ids, static function (int $id): bool {
            $Task = new Task($id);
            return !$Task->isSnapinTasking()
                && TaskType::WAKE_UP !== (int)$Task->get('typeID');
        }));
    }
    /**
     * Loads the optimal storage node
     *
     * @return void
     */
    protected function loadOptimalStorageNode()
    {
        $node = $this
            ->getImage()
            ->getStorageGroup()
            ->getOptimalStorageNode();
        $this->set('optimalStorageNode', $node);
    }
    /**
     * Gets the active task count
     *
     * @return int
     */
    public function getActiveTaskCount()
    {
        $find = [
            'stateID' => self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            ),
            'hostID' => $this->get('id')
        ];
        return Route::getCount(
            'task',
            $find
        );
    }
    /**
     * Returns the optimal storage node
     *
     * @return object
     */
    public function getOptimalStorageNode()
    {
        return $this->get('optimalStorageNode');
    }
    /**
     * Creates the tasking so I don't have to keep typing it in for each element.
     *
     * @param string   $taskName        the name to assign to the tasking
     * @param int      $taskTypeID      the task type id to set the tasking
     * @param string   $username        the username to associate with
     * @param int|null $groupID         the Storage Group ID to associate
     *                                  with; null when no group serves it
     * @param int|null $memID           the Storage Node ID to associate
     *                                  with; null when no node serves it
     * @param bool     $imagingTask     if the task is an imaging type
     * @param bool     $shutdown        if the task is to be shutdown once done
     * @param string   $passreset       if the task is a password reset task
     * @param bool     $debug           if the task is a debug task
     * @param bool     $wol             if the task is to wol
     * @param bool     $bypassbitlocker bypass bitlocker checks
     *
     * @return object
     */
    private function _createTasking(
        $taskName,
        $taskTypeID,
        $username,
        $groupID,
        $memID,
        $imagingTask = true,
        $shutdown = false,
        $passreset = false,
        $debug = false,
        $wol = false,
        $bypassbitlocker = false
    ) {
        $Task = (new Task())
            ->set('name', $taskName)
            ->set('createdBy', $username)
            ->set('hostID', $this->get('id'))
            ->set('isForced', 0)
            ->set('stateID', self::getQueuedState())
            ->set('typeID', $taskTypeID)
            ->set('storagegroupID', $groupID)
            ->set('storagenodeID', $memID)
            ->set('wol', (string)intval($wol))
            ->set('host', $this)
            ->set('image', $this->getImage())
            ->set('tasktype', new TaskType($taskTypeID))
            ->set('TaskState', new TaskState(self::getQueuedState()))
            ->set('StorageGroup', $this->getImage()->getStorageGroup())
            ->set('StorageNode', new StorageNode())
            ->set('NFSLastMemberID', $memID)
            ->set('bypassbitlocker', ($bypassbitlocker ? '1' : '0'));
        if ($imagingTask) {
            $Task->set('imageID', $this->getImage()->get('id'));
        }
        if ($shutdown) {
            $Task->set('shutdown', $shutdown);
        }
        if ($debug) {
            $Task->set('isDebug', $debug);
        }
        if ($passreset) {
            $Task->set('passreset', $passreset);
        }
        return $Task;
    }
    /**
     * Cancels and tasks/jobs for snapins on this host
     *
     * @param bool $serverFault set true when a task could not be canceled
     *
     * @throws \Exception when a task could not be canceled: the jobs are left
     *                    open and the new tasking is refused (#3409)
     *
     * @return void
     */
    private function _cancelJobsSnapinsForHost(&$serverFault = false)
    {
        $find = [
            'hostID' => $this->get('id'),
            'stateID' => self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            )
        ];
        $AllTasks = Route::getIds(
            'task',
            $find
        );
        $MyTask = $this->get('task')->get('id');
        $fileHosts = [];
        if (!(new TaskManager())->cancelTaskRows(
            array_diff((array)$AllTasks, (array)$MyTask),
            $fileHosts
        )) {
            $serverFault = true;
            throw new ServerFault(_('Unable to update task'));
        }
        $SnapinJobs = Route::getIds(
            'snapinjob',
            $find
        );
        (new SnapinTaskManager())
            ->update(
                [
                    'jobID' => $SnapinJobs,
                    'stateID' => self::fastmerge(
                        self::getQueuedStates(),
                        (array)self::getProgressState()
                    )
                ],
                '',
                [
                    'return' => -9999,
                    'details' => _('Canceled due to new tasking.'),
                    'stateID' => self::getCancelledState()
                ]
            );
        (new SnapinJobManager())
            ->update(
                ['id' => $SnapinJobs, 'stateID' => $find['stateID']],
                '',
                ['stateID' => self::getCancelledState()]
            );
        // A canceled task here can be one that FOS ran (#4701).
        (new TaskManager())->resetHostTokens($fileHosts);
        // The host keeps $MyTask, so its U-Boot file is written again.
        UbootTftpSync::removeMany($fileHosts);
    }
    /**
     * Returns the hosts that still have queued snapin work.
     *
     * A snapin job can outlive its task row (forum 18325). A queued task
     * without a job still needs an explicit cancellation before capture.
     *
     * @param array $hostIDs The host ids to check
     *
     * @return array The IDs, among $hostIDs, that have queued snapin work.
     */
    public static function queuedSnapinHosts(array $hostIDs)
    {
        $hostIDs = self::positiveIntIds($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        return PDODB::readOrFail(static function () use ($hostIDs): array {
            $queued = self::getQueuedState();
            $found = Route::getIds(
                'snapinjob',
                ['hostID' => $hostIDs, 'stateID' => [$queued]],
                'hostID'
            );
            $found = self::fastmerge($found, Route::getIds('task', [
                'hostID' => $hostIDs,
                'stateID' => [$queued],
                'typeID' => TaskType::SNAPINTASKS
            ], 'hostID'));
            $running = Route::getIds('snapinjob', [
                'hostID' => $hostIDs,
                'stateID' => [self::getCheckedInState(), self::getProgressState()]
            ], ['id', 'hostID']);
            if ($running) {
                $hasQueued = array_flip(Route::getIds('snapintask', [
                    'jobID' => array_column($running, 'id'),
                    'stateID' => [$queued]
                ], 'jobID'));
                foreach ($running as $job) {
                    if (isset($hasQueued[$job['id']])) {
                        $found[] = $job['hostID'];
                    }
                }
            }
            return array_values(array_unique(self::positiveIntIds($found)));
        });
    }
    /**
     * Refuses a capture over queued snapins (forum 18325)
     *
     * @param array $hostIDs The host ids about to be captured
     *
     * @throws \Exception when any of them has a live snapin job
     *
     * @return void
     */
    public static function assertNoQueuedSnapinsForCapture(array $hostIDs)
    {
        if (count(self::queuedSnapinHosts($hostIDs)) > 0) {
            throw new DeployRefused(
                _('Host has queued snapins. Let them finish, or cancel them, before a capture.')
            );
        }
    }
    /**
     * Cancels queued snapin jobs and tasks of the given hosts
     *
     * A new imaging task must not inherit the snapins an earlier task left
     * behind (forum 18325). This cancels each snapin task, each snapin job,
     * and each active snapin-typed task of the hosts.
     *
     * @param array $hostIDs     The host ids to clean up
     * @param bool  $serverFault set true when a task could not be canceled
     *
     * @throws \Exception when a task could not be canceled: the jobs are left
     *                    open and the new tasking is refused (#3409)
     *
     * @return void
     */
    public static function cancelQueuedSnapins(array $hostIDs, &$serverFault = false)
    {
        $hostIDs = self::positiveIntIds($hostIDs);
        if (count($hostIDs) < 1) {
            return;
        }
        $liveStates = [self::getQueuedState()];
        $SnapinTasks = Route::getIds(
            'task',
            [
                'hostID' => $hostIDs,
                'stateID' => $liveStates,
                'typeID' => [
                    TaskType::ALL_SNAPINS,
                    TaskType::SINGLE_SNAPIN
                ]
            ]
        );
        $fileHosts = [];
        if (!(new TaskManager())->cancelTaskRows($SnapinTasks, $fileHosts)) {
            $serverFault = true;
            throw new ServerFault(_('Unable to update task'));
        }
        $jobs = Route::getIds('snapinjob', [
            'hostID' => $hostIDs,
            'stateID' => self::getLiveStates()
        ]);
        if ($jobs) {
            (new SnapinTaskManager())->update(
                ['jobID' => $jobs, 'stateID' => $liveStates],
                '',
                [
                    'return' => -9999,
                    'details' => _('Canceled due to new tasking.'),
                    'stateID' => self::getCancelledState()
                ]
            );
            (new SnapinJobManager())->update(
                ['id' => $jobs, 'stateID' => $liveStates],
                '',
                ['stateID' => self::getCancelledState()]
            );
        }
        // Over SSH: not while a caller's transaction holds the rows, and a
        // rollback could not bring the files back.
        $removeFiles = static function () use ($fileHosts): void {
            UbootTftpSync::removeMany($fileHosts);
        };
        if (!PDODB::afterCommit($removeFiles)) {
            $removeFiles();
        }
    }
    /**
     * Creates the snapin tasking as needed
     *
     * @param int    $snapin The snapin to create tasking on (-1 = all)
     * @param bool   $error  Whether to die on error or not
     * @param object $Task   The task object
     *
     * @return void
     */
    private function _createSnapinTasking(
        $snapin = -1,
        $abortOnFailure = false,
        $error = false,
        $Task = false
    ) {
        try {
            // ADR 0038 decision 4. The "all snapins" list is RESOLVED once,
            // here, and written onto the task: the host's own associations
            // plus whatever its groups grant, in the order Resolver
            // promises. `snapinTasks` is already the snapshot, so a group
            // edited while this task is in flight does not change it --
            // re-tasking is the only way to pick a change up.
            //
            // Resolved ONCE and reused below rather than read twice. The old
            // code called $this->get('snapins') here for the emptiness guard
            // and again further down for the ids, which was harmless when
            // both came off the same loaded property and is not once the
            // answer involves a query.
            $resolved = [];
            if (-1 == $snapin) {
                $hostID = (int)$this->get('id');
                $resolved = Resolver::resolveSnapins([$hostID])[$hostID] ?? [];
                if (count($resolved) <= 0) {
                    throw new \Exception(_('No snapins associated'));
                }
            }
            $SnapinJob = $this->get('snapinjob');
            if (!$SnapinJob->isValid()) {
                $SnapinJob
                    ->set('hostID', $this->get('id'))
                    ->set('taskID', $Task->get('id'))
                    ->set('stateID', self::getQueuedState())
                    ->set('abortOnFail', (int)(bool)$abortOnFailure)
                    ->set(
                        'createdTime',
                        self::niceDate()
                        ->format('Y-m-d H:i:s')
                    );
                if (!$SnapinJob->save()) {
                    throw new ServerFault(_('Failed to create Snapin Job'));
                }
            } elseif ((int)$SnapinJob->get('abortOnFail')
                !== (int)(bool)$abortOnFailure
            ) {
                $SnapinJob
                    ->set('abortOnFail', (int)(bool)$abortOnFailure)
                    ->save();
            }
            $insert_fields = ['jobID', 'stateID', 'snapinID', 'sequence'];
            $insert_values = [];
            if ($snapin == -1) {
                $snapin = $resolved;
            }
            // Drop any 0/blank snapin id before it becomes a snapintask row
            // that renders as a phantom "null" snapin. Mirrors the same guard
            // save() applies to the snapinAssoc rows; legacy assoc rows that
            // predate that guard still carry a snapinID of 0.
            $snapin = self::positiveIntIds((array)$snapin);
            if (count($snapin) < 1) {
                throw new \Exception(_('No snapins associated'));
            }
            // The job id gets the same treatment as the snapin id above. A
            // task is only reachable through its job, so one inserted against
            // a jobID of 0 can never be shown, run or canceled -- it is a row
            // nothing can ever act on. save() failing is already caught above;
            // this catches a save that reported success without leaving an id
            // behind. See the matching guard in Group::createImagePackage().
            $snapinJobID = (int)$SnapinJob->get('id');
            if ($snapinJobID < 1) {
                throw new ServerFault(_('Failed to create Snapin Job'));
            }
            $nextSequence = 1;
            // listem order is ASC by the requested field, so the last row has max sequence.
            $existingTasks = Route::getList(
                'snapintask',
                ['jobID' => $snapinJobID],
                'AND',
                'sequence'
            );
            if (count($existingTasks) > 0) {
                $lastTask = end($existingTasks);
                $nextSequence = max(1, (int)$lastTask->sequence + 1);
            }
            foreach ((array)$snapin as &$snapinID) {
                $insert_values[] = [
                    $snapinJobID,
                    $this->getQueuedState(),
                    $snapinID,
                    $nextSequence++
                ];
                unset($snapinID);
            }
            if (count($insert_values) > 0) {
                (new SnapinTaskManager())
                    ->insertBatch(
                        $insert_fields,
                        $insert_values
                    );
            }
        } catch (\Exception $e) {
            if ($error) {
                // Only the task that this call is for. Another task of the
                // host, such as a waiting deploy, stays (#3524).
                if (in_array((int)$Task->get('typeID'), TaskType::SNAPINTASKS, true)) {
                    $Task->cancel();
                }
                throw $e;
            }
        }
        return $this;
    }
    /**
     * The filter for the queued session a multicast deploy joins instead of
     * creating its own.
     *
     * A deploy asked for in one IP family (#2152) joins only a session of
     * that family. With none, it creates a session in that family. Auto
     * joins any queued session for the image, as before. When sites are in
     * use, MulticastSession::joinableBySite() then keeps only the sessions
     * of the host's own sites.
     *
     * @param int   $imageID the image the deploy sends
     * @param array $states  the states a joinable session can be in
     * @param int   $groupID the storage group the host is served from
     * @param mixed $family  the family the deploy asked for
     *
     * @return array
     */
    public static function reuseSessionFilter($imageID, $states, $groupID, $family)
    {
        $filter = [
            'image' => $imageID,
            'stateID' => $states,
            'storagegroupID' => $groupID
        ];
        if (NodeAddress::isFamily($family)) {
            $filter['family'] = (int)$family;
        }
        return $filter;
    }
    /**
     * The filter for the session a host joins by name.
     *
     * One definition, so the join and the scope check of the API
     * (sessionsByName()) judge the same sessions. Two sessions of different
     * images can have one name, so the image counts too (#3431). The name is
     * in a list because a '%' in a plain value is a wildcard.
     *
     * @param string $name    the session name
     * @param int    $imageID the image the host receives
     * @param array  $states  the states a joinable session can be in
     * @param int    $groupID the storage group the host is served from
     *
     * @return array
     */
    public static function namedSessionFilter($name, $imageID, $states, $groupID)
    {
        return [
            'name' => [(string)$name],
            'image' => $imageID,
            'stateID' => $states,
            'storagegroupID' => $groupID
        ];
    }
    /**
     * The question that a stored answer of resolveStorageTarget() belongs to.
     *
     * @param Image    $Image             As for resolveStorageTarget().
     * @param object   $TaskType          As for resolveStorageTarget().
     * @param bool     $masterNode        As for resolveStorageTarget().
     * @param int|null $archiveGeneration As for resolveStorageTarget().
     * @param bool     $archivedMulticast As for resolveStorageTarget().
     *
     * @return string
     */
    private static function _targetKey($Image, $TaskType, bool $masterNode, ?int $archiveGeneration, bool $archivedMulticast): string
    {
        return implode(':', [
            (int)$Image->get('id'),
            (int)$TaskType->id,
            (int)$masterNode,
            $archiveGeneration ?? 'current',
            (int)$archivedMulticast
        ]);
    }
    /**
     * The addresses of a node, looked up once per request.
     *
     * @param StorageNode $node The node.
     *
     * @return string[]
     */
    private static function _addressesOf(StorageNode $node): array
    {
        return NetworkScopes::addressesByNode([['address' => self::canonicalIP($node->get('ip'))]])[0];
    }
    /**
     * The storage group and node an imaging task for this host is sent to.
     *
     * One rule for a single-host task and for each host of a group multicast
     * deploy (#2313). Plugins pick first: HOST_NEW_SETTINGS lets the Location
     * plugin name a node or a group. Every other place that resolves a node
     * for a host -- TaskingElement and IpxeBootMenu -- already fires it, but
     * tasking never did, so the Location plugin had no say in where a task
     * was pointed. For multicast that was decisive: the session is stamped
     * with the node's group, so it always landed in the image's group no
     * matter where the host was, only that group's master ever ran a
     * udp-sender, and clients at every other site waited on a stream that
     * could not reach them (#815). With the hook each location's hosts get a
     * session in their own group, served by the node next to them.
     *
     * A node carries its own group, and it is the node that ends up serving
     * the task, so that pairing wins over any group the hook set separately.
     * Otherwise the session could be stamped with one group while a node from
     * another streams it. With no answer from the hook the image's group is
     * used.
     *
     * Only a hook-chosen group is checked for the image; the image's own
     * group holds it by definition. Without the check the task is created
     * happily and the miss surfaces much later as a client sitting at gparted
     * until it times out, so say it here instead. Captures are exempt: they
     * write the image to the node rather than read it, and a first capture of
     * a new image has no association to find yet.
     *
     * This method reads and fires a hook. It does not check permissions and
     * writes nothing to the database. A refusal that hides a name writes it
     * to the fault log: see DeployPolicy::scopedText().
     *
     * @param Image  $Image      The image the task carries.
     * @param object $TaskType   The task type, as Route::getItem('tasktype')
     *                           returns it. By reference, as the hook gets
     *                           it that way.
     * @param bool   $masterNode True for a group multicast: one session has
     *                           one sender, which runs on the group's master,
     *                           so the node is the master of the chosen
     *                           group. A node the hook set then fixes the
     *                           group only. True for a capture too: it lands
     *                           on a master (ImageSource::assertLandable()).
     * @param int|null $archiveGeneration The archived generation of a unicast
     *                           deploy (#3332): only a node that holds it is
     *                           returned. Null for Current and for a multicast.
     * @param bool   $archivedMulticast True for an archived multicast. The
     *                           sender is the node that holds the generation
     *                           (MulticastSession::archiveSiteTarget()), so
     *                           the group a hook chose need not hold the
     *                           Current image, and its copy is not verified.
     *
     * @throws \Exception When the group is not valid, does not hold the image,
     *                    or has no node.
     *
     * @return array group (StorageGroup), node (StorageNode), and limit: the
     *               node and the group that a listener set, each null when it
     *               set none.
     */
    public function resolveStorageTarget($Image, &$TaskType, $masterNode = false, ?int $archiveGeneration = null, bool $archivedMulticast = false)
    {
        if ($this->_storageTargets) {
            $key = self::_targetKey($Image, $TaskType, (bool)$masterNode, $archiveGeneration, $archivedMulticast);
            if (isset($this->_storageTargets[$key])) {
                return $this->_storageTargets[$key];
            }
        }
        $isCapture = $TaskType->isCapture;
        [$StorageNode, $StorageGroup] = $this->_listenerTarget($TaskType);
        $sourceNodes = null === $archiveGeneration ? null
            : (new ImageArchiveManager())->deploymentNodeIDs((int)$Image->get('id'), $archiveGeneration);
        // An archived generation (#3332): the host's own node, the one a
        // listener such as the Location plugin chose, serves it when that
        // node holds the generation. Otherwise the listener's node and group
        // are dropped, and the pick below takes the least-loaded node of the
        // image's group that holds it.
        if (null !== $sourceNodes
            && (!($StorageNode instanceof StorageNode)
            || !$StorageNode->isValid()
            || !self::_canServeArchive($StorageNode, $sourceNodes))
        ) {
            $StorageNode = $StorageGroup = null;
        }
        if ($StorageNode instanceof StorageNode
            && $StorageNode->isValid()
        ) {
            $StorageGroup = $StorageNode->getStorageGroup();
        }
        $hookGroup = (
            $StorageGroup instanceof StorageGroup
            && $StorageGroup->isValid()
        );
        $limit = self::_deployLimit($StorageNode, $StorageGroup);
        if (!$hookGroup) {
            $StorageGroup = $Image->getStorageGroup();
        }
        if (!$StorageGroup->isValid()) {
            $message = _('The image storage group assigned is not valid');
            throw new DeployRefused($message);
        }
        if ($hookGroup && !($isCapture || $archivedMulticast)) {
            $inGroup = Route::getIds(
                'imageassociation',
                [
                    'imageID' => $Image->get('id'),
                    'storagegroupID' => $StorageGroup->get('id')
                ]
            );
            if (count($inGroup ?: []) < 1) {
                $message = DeployPolicy::scopedText(
                    sprintf(
                        '%s: %s -> %s',
                        _('Image is not replicated to this storage group'),
                        WimEdition::shownName((int)$Image->get('id'), (string)$Image->get('name')),
                        $StorageGroup->get('name')
                    ),
                    _('The image is not replicated to the storage group that this task would use'),
                    [
                        'image' => WimEdition::shownID((int)$Image->get('id')),
                        'storagegroup' => $StorageGroup->get('id')
                    ]
                );
                throw new DeployRefused($message);
            }
        }
        if ($masterNode) {
            // The group's master serves the session, whichever node the hook
            // named. The message is the one the group deploy always gave.
            $StorageNode = StorageGroup::masterNodeForTask($StorageGroup);
            if (!$StorageNode->isValid()) {
                throw new DeployRefused(_('Unable to find master Storage Node'));
            }
            // Under Require Verified the session's master needs a verified
            // copy (#2429); the sender reads the image from it.
            if (!$isCapture && !$archivedMulticast) {
                DeployPolicy::assertSessionVerified($Image, $StorageNode);
            }
            return ['group' => $StorageGroup, 'node' => $StorageNode, 'limit' => $limit];
        }
        // The creation layer of the deploy policy (#2429): a clear reason when
        // the task is made. One filtered pick does it for a node this method
        // chooses: under Require Verified getOptimalStorageNode() takes a
        // verified node, or throws when the group has none. A capture writes
        // the image, so it has no copy to need. The hand-off checks still
        // guard the node FOS is given.
        if (!($StorageNode instanceof StorageNode)
            || !$StorageNode->isValid()
        ) {
            if ($isCapture) {
                $StorageNode = $StorageGroup->getMasterStorageNode();
            } elseif (null !== $sourceNodes) {
                $StorageNode = $StorageGroup->getOptimalStorageNode(null, $sourceNodes);
            } else {
                try {
                    $StorageNode = $StorageGroup->getOptimalStorageNode(
                        (int)$Image->get('id')
                    );
                } catch (DeployRefused $e) {
                    // No verified copy in this group. A verified copy in
                    // another of the image's groups can still serve the
                    // client at boot, through its network scope, so the task
                    // is made, as a group deploy's is, and the boot check
                    // decides. With no verified copy anywhere it is refused.
                    DeployPolicy::assertImageHasVerifiedCopy($Image);
                    $StorageNode = $StorageGroup->getOptimalStorageNode();
                }
            }
        } elseif (!$isCapture && null === $sourceNodes) {
            // A node a listener chose has not been through the pick above.
            $picked = $StorageNode;
            try {
                $StorageNode = StorageGroup::repick($picked, (int)$Image->get('id'));
            } catch (DeployRefused $e) {
                throw new DeployRefused(
                    DeployPolicy::scopedText(
                        $e->getMessage(),
                        _('The image has no verified copy in the storage group that this deploy would use (policy Require Verified)'),
                        [
                            'image' => WimEdition::shownID((int)$Image->get('id')),
                            'storagegroup' => $picked->get('storagegroupID')
                        ]
                    )
                );
            }
            DeployPolicy::assertTaskVerified($Image, $StorageNode);
        }
        if (null !== $sourceNodes && !self::_canServeArchive($StorageNode, $sourceNodes)) {
            if (!in_array((int)$StorageNode->get('id'), $sourceNodes, true)) {
                throw new DeployRefused(_('The selected storage node does not have the archived generation'));
            }
            throw new DeployRefused(
                _('The storage node with the archived generation is disabled or has no client slots')
            );
        }
        if (!$StorageNode->isValid()) {
            $msg = sprintf(
                '%s %s',
                _('Could not find any'),
                _('nodes containing this image')
            );
            // An archived deploy reports this as a refusal (400), like the
            // storage group checks above, not as a server fault.
            throw null === $archiveGeneration ? new \Exception($msg) : new DeployRefused($msg);
        }
        return ['group' => $StorageGroup, 'node' => $StorageNode, 'limit' => $limit];
    }
    /**
     * The storage node and group that a listener, such as the Location plugin,
     * gives this host.
     *
     * @param object $TaskType The task type. By reference, as the listener gets
     *                         it that way.
     *
     * @return array [node, group] as the listener left them, null when it set none
     */
    private function _listenerTarget(&$TaskType): array
    {
        $Host = $this;
        $StorageGroup = $StorageNode = null;
        self::$HookManager->processEvent(
            'HOST_NEW_SETTINGS',
            [
                'Host' => &$Host,
                'StorageNode' => &$StorageNode,
                'StorageGroup' => &$StorageGroup,
                'TaskType' => &$TaskType
            ]
        );
        return [$StorageNode, $StorageGroup];
    }
    /**
     * The storage that a deploy cannot leave: the node that a listener set, or
     * its group when a pick chose the node (StorageNode::$isGroupPick).
     *
     * @param object|null $StorageNode  From _listenerTarget().
     * @param object|null $StorageGroup From _listenerTarget().
     *
     * @return array [node, group], each null for no limit
     */
    private static function _deployLimit($StorageNode, $StorageGroup): array
    {
        if ($StorageNode instanceof StorageNode && $StorageNode->isValid()) {
            return $StorageNode->isGroupPick ? [null, $StorageNode->getStorageGroup()] : [$StorageNode, null];
        }
        return [null, $StorageGroup instanceof StorageGroup && $StorageGroup->isValid() ? $StorageGroup : null];
    }
    /**
     * Refuse a unicast deploy to this host when no storage node that it can use
     * can serve the image (#4172). For the group deploy, which picks no node.
     *
     * @param Image  $Image    The image that holds the files.
     * @param object $TaskType The task type.
     *
     * @throws DeployRefused code 400, and it names the host when the user may
     *                       see it
     *
     * @return void
     */
    public function assertDeployTarget($Image, $TaskType): void
    {
        try {
            StoragePaths::assertDeployableFrom($Image, ...self::_deployLimit(...$this->_listenerTarget($TaskType)));
        } catch (DeployRefused $e) {
            throw new DeployRefused(
                DeployPolicy::scopedText(
                    sprintf('%s: %s', $this->get('name'), $e->getMessage()),
                    $e->getMessage(),
                    ['host' => $this->get('id')]
                ),
                $e->getCode(),
                $e
            );
        }
    }
    /**
     * Whether a node can serve an archived generation: it holds the
     * generation, is enabled and has a client slot (#3332).
     *
     * @param StorageNode $StorageNode The node.
     * @param int[]       $sourceNodes The nodes that hold the generation.
     *
     * @return bool
     */
    private static function _canServeArchive($StorageNode, array $sourceNodes): bool
    {
        return in_array((int)$StorageNode->get('id'), $sourceNodes, true)
            && 1 === (int)$StorageNode->get('isEnabled')
            && (int)$StorageNode->get('maxClients') >= 1;
    }
    /**
     * The refusal of a new task for a host that has one, naming the task in
     * the way (#4015).
     *
     * Plain text: it reaches the web page, iPXE, the API and the logs.
     *
     * @param Task $Task the active task
     *
     * @return string
     */
    public static function activeTaskMessage($Task): string
    {
        try {
            $type = trim((string)$Task->getTaskType()->get('name'));
            $state = trim((string)$Task->getTaskState()->get('name'));
            $created = (string)$Task->get('createdTime');
            if ('' !== $type && '' !== $state && self::validDate($created)) {
                return sprintf(
                    /* translators: 1: task type, 2: task state, 3: date and time */
                    _('This host already has an active task: %1$s (%2$s), created %3$s. Wait for it to end, or cancel it under Tasks, Active Tasks.'),
                    $type,
                    $state,
                    // A TIMESTAMP column, shown as the task list shows it.
                    self::toDisplayStored($created, false)
                        ->format(self::displayFormat('datetime'))
                );
            }
        } catch (\Throwable $e) {
            // An error about the text must not replace the refusal.
        }
        return _('This host already has an active task. Wait for it to end, or cancel it under Tasks, Active Tasks.');
    }
    /**
     * Creates tasking for the host based on the type
     *
     * @param object $TaskType        the task type, as
     *                                Route::getItem('tasktype') returns it
     *                                (#2259: it was documented as an int)
     * @param string $taskName        the name of the task
     * @param bool   $shutdown        whether to shutdown or reboot
     * @param bool   $debug           is this a debug task
     * @param mixed  $deploySnapins   snapins to deploy
     * @param bool   $isGroupTask     is the tasking a group task
     * @param string $username        the username creating the task
     * @param string $passreset       username that needs password reset
     * @param mixed  $sessionjoin     true joins the session named $taskName
     *                                that sends the host's image; a
     *                                MulticastSession joins that one. For a
     *                                Current one of another storage group, its
     *                                name and image count in the host's group.
     *                                An archived one is only joined as itself
     * @param bool   $wol             should we wake the host up
     * @param bool   $bypassbitlocker bypass bitlocker?
     * @param bool   $snapinAbortOnFailure abort remaining snapins on failure?
     * @param int    $sessExpected    clients a multicast session waits for
     * @param int    $sessMaxwait     seconds a multicast session waits
     * @param bool   $cancelSnapins   a capture cancels the host's queued
     *                                snapins instead of being refused over
     *                                them (forum 18325). A Deploy always
     *                                cancels them.
     * @param int    $family          the IP family a new multicast session
     *                                is sent in: 0 Auto, 4 or 6 (#2152). A
     *                                session that already exists keeps its own.
     * @param int    $imageID         reserved to align Host/Group signatures.
     *                                Host tasking does not use this value.
     * @param int    $taskImageID     the image a unicast Deploy task carries
     *                                (#2213). 0 keeps the host's own image.
     *                                The task row names it (for an edition
     *                                the image that holds the file, #3571)
     *                                and the host's
     *                                assigned image is never touched, in
     *                                memory or in the database. A separate
     *                                parameter from $imageID on purpose: the
     *                                REST route and the scheduler pass
     *                                $imageID to a host as well, and a host
     *                                has always ignored it. Ignored for
     *                                anything but a unicast Deploy.
     * @param bool|int $diskSelect    the task asks FOS or the WinPE script
     *                                to let the person at the client choose
     *                                the target disk.
     *                                0 (or false) is off. 1 (or true)
     *                                always asks, the web Deploy tick
     *                                (#2419): refused for anything but a
     *                                unicast Deploy of an image that is not
     *                                a multiple-disk (mpa) image. 2 asks
     *                                only when several disks qualify, the
     *                                boot-menu Deploy Image (#2640): never
     *                                refused, because its callers ask for
     *                                it only where it applies. It is
     *                                stored 0 on anything but a unicast
     *                                Deploy.
     * @param bool   $firmwareFirst   a unicast Deploy (type 1) installs the
     *                                approved firmware updates before it
     *                                images (#2457). Stored '0' for every
     *                                other type. The caller checks the
     *                                tasktype.30 permission.
     * @param int|null $archiveGeneration the archived generation a deploy
     *                                sends. Null is Current.
     * @param callable|null $guard    runs the writes, which it gets as a
     *                                callable, under its own locks. All that
     *                                asks a node or a plugin comes before it,
     *                                the Wake-on-LAN after it
     *                                (TaskConflicts::admit()). Null: no lock.
     *
     * @return string
     */
    public function createImagePackage(
        $TaskType,
        $taskName = '',
        $shutdown = false,
        $debug = false,
        $deploySnapins = false,
        $isGroupTask = false,
        $username = '',
        $passreset = '',
        $sessionjoin = false,
        $wol = false,
        $bypassbitlocker = false,
        $snapinAbortOnFailure = false,
        $sessExpected = 0,
        $sessMaxwait = 0,
        $cancelSnapins = false,
        $family = NodeAddress::FAMILY_AUTO,
        $imageID = 0,
        $taskImageID = 0,
        $diskSelect = false,
        $firmwareFirst = false,
        ?int $archiveGeneration = null,
        ?callable $guard = null
    ) {
        $args = func_get_args();
        $create = fn () => $this->_createImagePackage(...$args);
        return $TaskType->isImagingTask || $TaskType->isSnapinTasking
            ? TaskOrder::withHosts([(int)$this->get('id')], $create)
            : $create();
    }

    /**
     * Creates the native host task with its admission serialized.
     */
    private function _createImagePackage(
        $TaskType,
        $taskName = '',
        $shutdown = false,
        $debug = false,
        $deploySnapins = false,
        $isGroupTask = false,
        $username = '',
        $passreset = '',
        $sessionjoin = false,
        $wol = false,
        $bypassbitlocker = false,
        $snapinAbortOnFailure = false,
        $sessExpected = 0,
        $sessMaxwait = 0,
        $cancelSnapins = false,
        $family = NodeAddress::FAMILY_AUTO,
        $imageID = 0,
        $taskImageID = 0,
        $diskSelect = false,
        $firmwareFirst = false,
        ?int $archiveGeneration = null,
        ?callable $guard = null
    ) {
        if ($this->isMaintenanceOnly()) {
            throw new DeployRefused(_('A temporary maintenance host cannot receive a regular task.'));
        }
        // Only a unicast Deploy takes a picked image: a capture writes INTO
        // the host's image, and a multicast session carries its own.
        $isUnicastDeploy = $TaskType->isDeploy && !$TaskType->isMulticast;
        $multicastGeneration = $TaskType->isMulticast ? $archiveGeneration : null;
        if (null !== $multicastGeneration) {
            $archiveGeneration = null;
        }
        $deferArchiveBoot = (null !== $archiveGeneration && $isGroupTask) || null !== $multicastGeneration;
        $chosenImageID = $isUnicastDeploy ? (int)$taskImageID : 0;
        // The disk-select mode the task row stores (#2640): 0, 1 or 2. A
        // bool true is the web tick, mode 1. Mode 2 is never refused, so a
        // task type it does not apply to stores 0, not a stray 2.
        $diskSelectMode = (2 === (int)$diskSelect)
            ? ($isUnicastDeploy ? 2 : 0)
            : ($diskSelect ? 1 : 0);
        if (!$sessionjoin) {
            $taskName .= ' - '
                . $this->get('name')
                . ' '
                . self::niceDate()
                    ->setTimezone(self::defaultDisplayTimeZone())
                    ->format('Y-m-d H:i:s');
        }
        $isBootMenu = 1 === preg_match('#/service/ipxe/boot.php#', (string)self::$scriptname);
        // A throw that sets this also has the code 500, or is a ServerFault,
        // for isRefusal().
        $serverFault = false;
        // A session this call created, until a task is associated with it.
        $newSession = null;
        // The task this call saved, for the same reason.
        $newTask = null;
        $capturePoolID = null;
        // A task that is not imaging has neither.
        $StorageGroup = $StorageNode = null;
        try {
            if (null !== $archiveGeneration && (!$isUnicastDeploy || $archiveGeneration < 0)) {
                throw new DeployRefused(_('Select an archived generation only for a unicast deploy'));
            }
            if (null !== $multicastGeneration
                && ($multicastGeneration < 0 || (null === $guard && !self::$DB->hasActiveTransaction()) || $sessionjoin)
            ) {
                throw new DeployRefused(_('Select a valid archive generation for a new multicast session'));
            }
            if (!$this->isValid()) {
                throw new DeployRefused(_('Host is not valid'));
            }
            // The task of an edition names the image that holds the WIM file
            // (#3571). From here on that image is the picked one, so the
            // image of the host does not change.
            $edition = WimEdition::TASK_FIELDS;
            if ($isUnicastDeploy && null === $archiveGeneration) {
                $edition = WimEdition::forTask(
                    $chosenImageID > 0 ? new Image($chosenImageID) : $this->getImage()
                );
                if ($edition['wimIndex'] > 0) {
                    $chosenImageID = (int)$edition['image']->get('id');
                }
            }
            $Task = $this->get('task');
            // A Wake-up (type 14) only sends Wake-on-LAN and logs itself as a
            // completed row. It must never adopt the host's live task: the
            // code below would mark that task in progress and complete, and a
            // queued snapin task would end without running (#2744). Give it
            // its own empty task, and put the host's task back afterward.
            $liveTask = null;
            if (14 == $TaskType->id && $Task->isValid()) {
                $liveTask = $Task;
                $Task = new Task();
            }
            // Report the running FOS task before looking at queued work.
            if ($TaskType->isImagingTask && ($running = $this->_runningFosTask())) {
                throw new DeployRefused(self::activeTaskMessage($running));
            }
            // A capture must not silently cancel queued snapins (forum 18325).
            // Refuse before the cancel block below, which would cancel them.
            // The refusal writes nothing, so it can stay this early; the
            // cancel itself waits until the task is certain (see below).
            if ($TaskType->isCapture && !$cancelSnapins) {
                self::assertNoQueuedSnapinsForCapture(
                    [(int)$this->get('id')]
                );
            }
            // #2419: choosing the target disk at the client is for a
            // single-host unicast Deploy of a single-disk image. Refuse
            // before anything is written. Mode 1 only: the boot-menu mode 2
            // is asked for only where it applies (#2640).
            if (1 === $diskSelectMode) {
                if (!$isUnicastDeploy) {
                    throw new \Exception(
                        _('Choosing the target disk at the client works only for a single-host unicast Deploy')
                    );
                }
                $diskImage = $chosenImageID > 0
                    ? new Image($chosenImageID)
                    : $this->getImage();
                // An archived generation has its own image type. It is
                // checked below, with the settings recorded for it.
                if (null === $archiveGeneration
                    && $diskImage->getImageType()->get('type') === 'mpa'
                ) {
                    throw new DeployRefused(
                        _('Choosing the target disk at the client does not support a multiple-disk image')
                    );
                }
            }
            $activeImaging = new Task();
            $staleTask = null;
            if ($TaskType->isImagingTask || $TaskType->isSnapinTasking) {
                foreach (TaskOrder::liveTasks($this) as $active) {
                    if ($active->isDeploy() || $active->isCapture()) {
                        $activeImaging = $active;
                        break;
                    }
                    // Replacement must see the full queue even when the web
                    // request narrows the legacy task lookup to imaging.
                    if ($TaskType->isImagingTask && null === $staleTask
                        && !$active->isSnapinTasking() && !$active->getTaskType()->isImagingTask()
                    ) {
                        $staleTask = $active;
                    }
                }
            }
            if ($TaskType->isImagingTask) {
                if ($activeImaging->isValid()) {
                    throw new DeployRefused(self::activeTaskMessage($activeImaging));
                }
                $Task = new Task();
            }
            if ($TaskType->isSnapinTasking && $activeImaging->isValid()) {
                // A submission made after imaging has its own task and job.
                $Task = new Task();
                $this->set('snapinjob', new SnapinJob());
            }

            // Snapin Tasking
            if ($TaskType->isSnapinTasking) {
                // Refuse every snapin on a host that has none before the
                // cancel and the relabel below, so its queued snapins stay
                // queued (#3801). _createSnapinTasking() refuses it too late.
                if (-1 == $deploySnapins) {
                    $hostID = (int)$this->get('id');
                    $resolved = Resolver::resolveSnapins([$hostID]);
                    if (!self::positiveIntIds($resolved[$hostID] ?? [])) {
                        throw new \Exception(_('No snapins associated'));
                    }
                }
                switch ($TaskType->id) {
                    case TaskType::SINGLE_SNAPIN:
                        // CONVERTS an existing task; never creates one.
                        //
                        // The conversion exists because a host has one task
                        // row and several queued snapins: asking for a second,
                        // different snapin while one is already queued leaves
                        // a task that is no longer about a single snapin, so
                        // it is relabeled All Snapins.
                        //
                        // None of that is true of a host with no live task,
                        // and this arm used to run for one anyway. $Task is
                        // then an empty object, no snapin is queued, so
                        // $curSnapins is empty, in_array() is false, and three
                        // fields plus a save() INSERT a task typed All Snapins
                        // and named "Multiple Snapin -- orig Single" -- for a
                        // first, ordinary, single-snapin task. Being valid, it
                        // then skips _createTasking() below, so the type is
                        // never corrected. Only the one snapin the admin
                        // picked is ever queued, so the task RUNS right and
                        // reads wrong, in the list and in the audit trail.
                        // Reported in forum topic 18238.
                        //
                        // 1.5 guarded the whole block on $Task->isValid()
                        // (host.class.php:1359); e959f9d70 lost the guard
                        // while flattening the surrounding branches in 2018.
                        //
                        // Only a snapin task is relabeled. A Deploy or any
                        // other task stays as it is, and the snapin goes into
                        // the host's snapin job (#3524).
                        if (!$Task->isValid()
                            || !in_array((int)$Task->get('typeID'), TaskType::SNAPINTASKS, true)
                        ) {
                            break;
                        }
                        $find = [
                            'jobID' => $this->get('snapinjob')->get('id'),
                            'stateID' => self::fastmerge(
                                $this->getQueuedStates(),
                                (array)$this->getProgressState()
                            )
                        ];
                        $curSnapins = Route::getIds(
                            'snapintask',
                            $find,
                            'snapinID'
                        );
                        if (!in_array($deploySnapins, $curSnapins)) {
                            $Task
                                ->set('name', _('Multiple Snapin -- orig Single'))
                                ->set('typeID', TaskType::ALL_SNAPINS);
                            if (!$Task->save()) {
                                $serverFault = true;
                                throw new \Exception(_('Unable to update task'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                            }
                        }
                        break;
                    case TaskType::ALL_SNAPINS:
                        if (!$activeImaging->isValid()) {
                            $this->_cancelJobsSnapinsForHost($serverFault);
                        }
                        break;
                }
            }
            // Refuse a Secure Boot enrollment the target cannot run.
            //
            // This is the payoff for schema step 376, and it is the same
            // shape of argument as the architecture check further down: the
            // task does not fail loudly on an enforcing machine, it fails by
            // the machine never booting FOS at all. The admin sees a host
            // that PXE booted, refused the kernel, and rebooted -- which
            // looks like a broken image or a broken network, not like a task
            // that was never eligible.
            //
            // ADR 0008 states this constraint in the task's own description,
            // which is the last thing an admin reads before scheduling. That
            // was the only enforcement there could be while nothing recorded
            // what a machine was; now something does, so it is checked.
            //
            // Advisory data, deliberately used for an advisory purpose. The
            // value comes from an unauthenticated boot request, so this is
            // NOT a security control and must never become one -- a host that
            // spoofed "disabled" earns itself a task that cannot work, which
            // is exactly what happens today with no record at all. See ADR
            // 0029. What it is NOT allowed to do is refuse on a guess:
            // isEnrollmentTarget() lets UNKNOWN through, so an upgraded server
            // whose fleet has not PXE booted yet behaves exactly as it does
            // now, and only a positively-reported bad state is refused.
            if (TaskType::ENROLL_SECUREBOOT == $TaskType->id) {
                $sbRefusal = SecureBootState::refusalReason(
                    $this->get('sbstate')
                );
                if ('' !== $sbRefusal) {
                    throw new \Exception($sbRefusal);
                }
            }
            // The picked image (#2213), else the host's own. The checks
            // below (valid, enabled, architecture, storage group) all run
            // against whichever this is.
            $Image = $chosenImageID > 0
                ? new Image($chosenImageID)
                : $this->getImage();
            // A join by name of an archived session is judged by the values
            // recorded for it, as a join of the session itself is. The name
            // finds it before the checks of the Current image below. A
            // lookup that fails refuses the task: a new Current session must
            // not take the place of the one the caller named.
            if ($TaskType->isMulticast && $sessionjoin && !($sessionjoin instanceof MulticastSession)
                && MulticastSession::liveArchivedByName((string)$taskName)
            ) {
                $named = $this->sessionsByName($TaskType, (string)$taskName)[0] ?? null;
                if ($named && null !== $named->archiveGeneration()) {
                    $sessionjoin = $named;
                }
            }
            $archivedJoin = $sessionjoin instanceof MulticastSession
                && null !== $sessionjoin->archiveGeneration();
            if ($archivedJoin
                && !MulticastSession::acceptsHost((int)$sessionjoin->get('id'), (int)$this->get('id'))
            ) {
                throw new DeployRefused(_('That session belongs to another site'));
            }
            if ($archivedJoin && (int)$sessionjoin->get('image') !== (int)$Image->get('id')) {
                throw new DeployRefused(_('That multicast session does not send the image of this host'));
            }
            $imagingTypes = $TaskType->isImagingTask;
            $isCapture = $TaskType->isCapture;
            if ($imagingTypes) {
                if (!$Image->isValid()) {
                    throw new DeployRefused(_('Image is not valid'));
                }
                if (null === $archiveGeneration && null === $multicastGeneration && !$archivedJoin) {
                    // A WIM image needs a registered host and no
                    // firmware-first step (#3029 U5).
                    ImagingEngine::assertTaskAllowed(
                        $Image,
                        (int)$TaskType->id,
                        (bool)$TaskType->isMulticast,
                        !$this->get('pending'),
                        $firmwareFirst && TaskType::DEPLOY == $TaskType->id,
                        (bool)$TaskType->isCapture,
                        false,
                        (int)$this->get('hardwareModelID')
                    );
                }
                if (!$Image->get('isEnabled')) {
                    throw new DeployRefused(_('Image is not enabled'));
                }
                // Two captures of one image write one folder. Refuse before
                // anything is written, so the refusal changes nothing. The
                // host's own capture task is not a conflict: re-tasking the
                // same host stays "already has an active task".
                if ($isCapture) {
                    $Image->assertCapturable();
                    ImageSource::assertNoOtherCapture(
                        (int)$Image->get('id'),
                        (string)$Image->get('name'),
                        (int)$this->get('id')
                    );
                }
                // Refuse a deploy the target cannot possibly boot.
                //
                // Capture is exempt: the image is being written from this
                // host, not run on it, so there is nothing to be incompatible
                // with -- and it is the capture that gives the image its
                // architecture in the first place.
                //
                // Worth catching here rather than letting it run because the
                // deploy SUCCEEDS. partclone writes the bytes, the task goes
                // Complete and every report is green; the disk just holds a
                // bootloader and binaries the machine cannot execute. The
                // failure surfaces at the next power-on looking like dead
                // hardware rather than like the wrong image, which is the
                // expensive way to find out.
                //
                // Architecture::canRun() allows anything it cannot disprove,
                // so this only fires when both architectures are recorded AND
                // incompatible. See schema steps 369/370/372.
                //
                // Both sides are read as NAMES through the relation rather
                // than compared as ids: two ids being different is not the
                // question -- i386 and x86_64 are different rows and are
                // compatible in one direction -- and an id says nothing a
                // human can read back in the refusal message.
                //
                // An archived generation can have another architecture than
                // the current image (#3402). It is checked below, with the
                // settings recorded for it. A multicast join is checked when
                // its session is known, because that can be an archived one.
                $archOfSession = $TaskType->isMulticast && $sessionjoin;
                if (!$isCapture && null === $archiveGeneration
                    && null === $multicastGeneration && !$archOfSession
                ) {
                    $imageArchName = $Image->get('arch')->get('name');
                    $this->_assertCanRunArch((string)$imageArchName);
                }
                // Where the task goes is one rule, shared with the group
                // multicast deploy (#2313): see resolveStorageTarget().
                // A single-host multicast is a group multicast of one: its
                // sender runs on the group's master, so the master is the
                // node (the third argument), not the optimal node. A capture
                // lands on a master only, whichever node a location names.
                $target = $this->resolveStorageTarget(
                    $Image,
                    $TaskType,
                    $TaskType->isMulticast || $isCapture,
                    $archiveGeneration,
                    $archivedJoin || null !== $multicastGeneration
                );
                if (null !== $multicastGeneration) {
                    $site = MulticastSession::archiveSiteTarget(
                        $Image,
                        $this,
                        $target['node'],
                        (int)$family,
                        (new ImageArchiveManager())->deploymentNodeIDs((int)$Image->get('id'), $multicastGeneration)
                    );
                    if ($site) {
                        $target = ['group' => $site[0], 'node' => $site[1]];
                    }
                }
                $StorageGroup = $target['group'];
                $StorageNode = $target['node'];
                if ($isCapture) {
                    $capturePoolID = StoragePaths::admitCapture($Image, $StorageNode);
                }
                // The last refusal before the first write (#3973). An
                // archived generation is Partclone, whatever the image is now.
                if (null === $archiveGeneration && null === $multicastGeneration && !$archivedJoin) {
                    if ($TaskType->isMulticast) {
                        StoragePaths::assertMulticast($Image, (int)$StorageGroup->get('id'));
                    } elseif (!$isCapture) {
                        StoragePaths::assertDeployableFrom($Image, ...$target['limit']);
                    }
                    ImagingEngine::assertWimMedia($Image);
                }
                // A picked image leaves the host alone: its assigned image
                // is not changed in memory, so there is nothing to restore
                // or to save.
                if ($chosenImageID < 1) {
                    $imageTaskImgID = $this->get('imageID');
                    $hostsWithImgID = Route::getIds(
                        'host',
                        ['imageID' => $imageTaskImgID]
                    );
                    $realImageID = Route::getIds(
                        'host',
                        ['id' => $this->get('id')],
                        'imageID'
                    );
                    if (!in_array($this->get('id'), $hostsWithImgID)) {
                        $realImageID = array_shift($realImageID);
                        $this->set(
                            'imageID',
                            $realImageID
                        );
                        if (!$this->save()) {
                            $serverFault = true;
                            throw new \Exception(_('Could not update host'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                        }
                    }
                    $this->set('imageID', $imageTaskImgID);
                }
            }
            // Multicast: find the session to join, and refuse a closed one or
            // a full pool, BEFORE the cancel below and before the task row is
            // written. Both refusals used to come after the row and after
            // the snapin cancel, so a refused Multicast left a task row and
            // had already canceled the host's snapins (forum 18325). The
            // lookup only reads; the session itself is still created below.
            $assoc = false;
            $MulticastSession = null;
            if ($TaskType->isMulticast) {
                $showStates = self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                );
                // Both lookups are scoped to the group this host will be
                // served from. A session only ever has one sender, running on
                // its group's master, so a host that joins a session outside
                // its own group is joining a stream that will never reach it.
                // Unscoped, hosts at every site piled into whichever session
                // for the image existed first. Scoped, each site's hosts
                // converge on their own session -- same name, own group, own
                // port, own local sender.
                //
                // An archived session is the exception: the node that holds
                // the generation sends it, whatever its group. The session
                // is already known, so only its state is read again.
                $mcGroupID = $StorageNode->get('storagegroupID');
                if ($archivedJoin) {
                    $MCSessions = Route::getList(
                        'multicastsession',
                        ['id' => $sessionjoin->get('id'), 'stateID' => $showStates]
                    );
                    $assoc = true;
                } elseif ($sessionjoin) {
                    $MCSessions = Route::getList(
                        'multicastsession',
                        self::namedSessionFilter(
                            $taskName,
                            $Image->get('id'),
                            $showStates,
                            $mcGroupID
                        )
                    );
                    $assoc = true;
                    // A session of another site does not take this host, and
                    // no new session takes its place (#3535).
                    $named = array_filter($MCSessions);
                    $MCSessions = array_filter(
                        $named,
                        function ($session) {
                            return MulticastSession::acceptsHost(
                                (int)$session->id,
                                (int)$this->get('id')
                            );
                        }
                    );
                    if ($named && !$MCSessions) {
                        throw new \Exception(
                            _('That session belongs to another site')
                        );
                    }
                } else {
                    $MCSessions = Route::getList(
                        'multicastsession',
                        self::reuseSessionFilter(
                            $Image->get('id'),
                            $showStates,
                            $mcGroupID,
                            $family
                        )
                    );
                    $MCSessions = MulticastSession::joinableBySite(
                        (array)$MCSessions,
                        (int)$this->get('id')
                    );
                }
                $MultiSessJoin = array_values(
                    array_filter(
                        $MCSessions
                    )
                );
                // Two sessions can have one name. A caller that knows its
                // session gets that one.
                // When the host is served from another group, the name finds
                // that group's Current session of the same image. An archived
                // session is only ever joined as itself.
                if ($sessionjoin instanceof MulticastSession) {
                    foreach ($MultiSessJoin as $found) {
                        if ((int)$found->id === (int)$sessionjoin->get('id')) {
                            $MultiSessJoin = [$found];
                            break;
                        }
                    }
                }
                if (null !== $multicastGeneration) {
                    $MultiSessJoin = [];
                } elseif (!$archivedJoin) {
                    // The name can also be that of an archived session. The
                    // join by name above has already taken one that wins.
                    $MultiSessJoin = array_values(array_filter($MultiSessJoin, static function ($session) {
                        return null === (new MulticastSession($session->id))->archiveGeneration();
                    }));
                }
                // Several sessions can match a name: take the first open one. The
                // refusal below is for when none is open (#3431).
                if ($sessionjoin && count($MultiSessJoin) > 1) {
                    foreach ($MultiSessJoin as $found) {
                        if ((new MulticastSession($found->id))->isJoinable()) {
                            $MultiSessJoin = [$found];
                            break;
                        }
                    }
                }
                if (count($MultiSessJoin ?: [])) {
                    $MulticastSession = array_shift($MultiSessJoin);
                    $MulticastSession = new MulticastSession($MulticastSession->id);
                    if (null === $MulticastSession->archiveGeneration()) {
                        ImagingEngine::assertAllowed($MulticastSession->getImage(), true);
                    }
                    $MulticastSession = self::_openSession($MulticastSession, (bool)$sessionjoin);
                }
                unset($MultiSessJoin);
                if ($archivedJoin && (!$MulticastSession || (int)$MulticastSession->get('id') !== (int)$sessionjoin->get('id'))) {
                    throw new DeployRefused(_('The archived multicast session is unavailable for this host'));
                }
                if ($MulticastSession && null !== $MulticastSession->archiveGeneration()) {
                    $StorageNode = $MulticastSession->siteNode();
                    if (null === $StorageNode) {
                        throw new DeployRefused(_('The multicast sender is unavailable'));
                    }
                    // The task row names the sender's group with its node.
                    $StorageGroup = new StorageGroup($MulticastSession->get('storagegroupID'));
                }
                // Before the session below is made and anything is canceled.
                if ($MulticastSession && null !== $MulticastSession->archiveGeneration()) {
                    $this->assertCanRunSession($MulticastSession);
                } elseif (null !== $multicastGeneration) {
                    $this->assertCanRunGeneration(
                        $Image,
                        $multicastGeneration,
                        (int)$StorageNode->get('id')
                    );
                } elseif ($sessionjoin) {
                    $this->_assertCanRunArch((string)$Image->get('arch')->get('name'));
                }
                if (!($MulticastSession instanceof MulticastSession
                    && $MulticastSession->isValid())
                ) {
                    MulticastSession::assertCapacity();
                } elseif ($sessionjoin) {
                    // A host that joins a session by name takes the
                    // session's Session Shutdown box (msShutdown) as well as
                    // the caller's own flag. Nothing read it before (#2213):
                    // a host that joined from the boot menu or through the
                    // API rebooted however the box was set.
                    $shutdown = $shutdown
                        || (bool)$MulticastSession->get('shutdown');
                }
            }
            $write = function () use (
                $TaskType,
                $taskName,
                $Image,
                $StorageGroup,
                $StorageNode,
                &$MulticastSession,
                &$newSession,
                &$newTask,
                &$Task,
                &$serverFault,
                &$assoc,
                $sessExpected,
                $sessMaxwait,
                $shutdown,
                $family,
                $archiveGeneration,
                $multicastGeneration,
                $staleTask,
                $cancelSnapins,
                $username,
                $imagingTypes,
                $passreset,
                $debug,
                $wol,
                $bypassbitlocker,
                $capturePoolID,
                $chosenImageID,
                $edition,
                $diskSelectMode,
                $firmwareFirst,
                $deploySnapins,
                $snapinAbortOnFailure,
                $sessionjoin,
                $guard
            ): void {
                // The guard waited for its locks: the session can have started
                // and another one can have taken the last place since then.
                if (null !== $guard && $TaskType->isMulticast) {
                    if ($MulticastSession instanceof MulticastSession && $MulticastSession->isValid()) {
                        $MulticastSession = self::_openSession(
                            new MulticastSession($MulticastSession->get('id')),
                            (bool)$sessionjoin
                        );
                    }
                    if (!($MulticastSession instanceof MulticastSession && $MulticastSession->isValid())) {
                        MulticastSession::assertCapacity();
                    }
                }
                // A multicast task with no session to join gets a new one here,
                // before anything below is written (#2892). The port is picked
                // and the session saved under one lock, so no other session
                // takes the port between the two. A busy lock then throws before
                // any cancel or task row, so the caller's retry can succeed.
                if ($TaskType->isMulticast
                    && !($MulticastSession instanceof MulticastSession
                    && $MulticastSession->isValid())
                ) {
                    $MulticastSession = $newSession = MulticastSession::withPortLock(
                        function () use (
                            $taskName,
                            $Image,
                            $StorageNode,
                            $sessExpected,
                            $sessMaxwait,
                            $shutdown,
                            $family,
                            $multicastGeneration,
                            &$serverFault
                        ) {
                            $Session = (new MulticastSession())
                                ->set('name', $taskName)
                                ->set('port', MulticastSession::allocatePort())
                                // $Image, not getImage(): the save() above loads
                                // the host's stored image again, and the boot
                                // menu joins with the session's image (#3431).
                                ->set('logpath', $Image->get('path'))
                                ->set('image', $Image->get('id'))
                                ->set('interface', $StorageNode->get('interface'))
                                // QUEUED, never NULL or 0. Same reason as
                                // Group::createImagePackage()'s session: the
                                // daemon selects on stateID IN getQueuedStates(),
                                // and the NULL schema step 386 introduced matches
                                // no IN list, so nothing ever started the sender.
                                // Forum topic 18238.
                                ->set('stateID', self::getQueuedState())
                                ->set('starttime', self::niceDate()->format('Y-m-d H:i:s'))
                                ->set('percent', 0)
                                ->set('isDD', $Image->get('imageTypeID'))
                                ->set('storagegroupID', $StorageNode->get('storagegroupID'))
                                ->set('clients', -1)
                                // sessclients is what makes a session joinable by
                                // name and what udp-sender holds for; leaving it at
                                // 0 is why sessions created from a booting machine
                                // could never be joined by anyone else.
                                ->set('sessclients', max(0, (int)$sessExpected))
                                ->set(
                                    'maxwait',
                                    $sessMaxwait > 0
                                    ? (int)$sessMaxwait
                                    : self::getSetting('FOG_UDPCAST_MAXWAIT') * 60
                                )
                                ->set('shutdown', (int)$shutdown)
                                ->set('family', (int)$family)
                                ->set(
                                    'siteID',
                                    MulticastSession::siteForHosts(
                                        [(int)$this->get('id')]
                                    )
                                );
                            if (null !== $multicastGeneration) {
                                $Session->set('nodeID', $StorageNode->get('id'));
                                $Session->saveArchived($StorageNode, $multicastGeneration);
                            } elseif (!$Session->save()) {
                                $serverFault = true;
                                throw new \Exception(_('Failed to create multicast task'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                            }
                            return $Session;
                        }
                    );
                }
                // A Deploy starts clean; a capture does only when asked to. Cancel
                // the snapins an earlier task left queued, and drop the cached job
                // so a Deploy with snapins opens a new job instead of appending to
                // the canceled one (forum 18325). This is the last point before
                // the task row is written, on purpose: a task refused by any check
                // above (InTask, image, storage node, multicast session) must not
                // have canceled anything. The same goes for the stale non-imaging
                // task set aside above.
                $cancelPrior = function () use (
                    $staleTask,
                    $TaskType,
                    $cancelSnapins,
                    &$serverFault
                ): void {
                    // It can have started since the check above (#4696).
                    if ($staleTask && ($running = $this->_runningFosTask())) {
                        throw new DeployRefused(self::activeTaskMessage($running));
                    }
                    if ($staleTask && !$staleTask->cancel()) {
                        $serverFault = true;
                        throw new ServerFault(_('Unable to update task'));
                    }
                    if ($TaskType->isDeploy || ($TaskType->isCapture && $cancelSnapins)) {
                        self::cancelQueuedSnapins([(int)$this->get('id')], $serverFault);
                        $this->set('snapinjob', new SnapinJob());
                    }
                };
                $username = ($username ? $username : self::$FOGUser->get('name'));
                if (!$Task->isValid()) {
                    $Task = $this->_createTasking(
                        $taskName,
                        $TaskType->id,
                        $username,
                        // A non-imaging task -- inventory, wake-up, a snapin-only
                        // run -- is served by no storage group and no node, and
                        // "none" is NULL now that taskNFSGroupID and
                        // taskNFSMemberID are nullable and constrained (ADR
                        // 0031). The 0 that used to stand for it is not a
                        // nfsGroups row, so the INSERT is refused outright with
                        // 1452 and the task cannot be created at all.
                        $imagingTypes ? $StorageGroup->get('id') : null,
                        $imagingTypes ? $StorageNode->get('id') : null,
                        $imagingTypes,
                        $shutdown,
                        $passreset,
                        $debug,
                        $wol,
                        $bypassbitlocker
                    );
                    if (null !== $capturePoolID) {
                        $Task->pinCapturePool($capturePoolID);
                    }
                    // The task names the image it deploys: the picked one, else
                    // the host's own (#2213).
                    $Task->set(
                        'imageID',
                        $chosenImageID > 0 ? $chosenImageID : $this->get('imageID')
                    );
                    if ($edition['wimIndex'] > 0) {
                        $Task->set('image', $edition['image']);
                        foreach (array_keys(WimEdition::TASK_FIELDS) as $field) {
                            $Task->set($field, $edition[$field]);
                        }
                    }
                    // #2419: the boot line carries diskselect=1 for mode 1, and
                    // diskselect=multi for mode 2 (#2640).
                    $Task->set('diskselect', $diskSelectMode);
                    // #2457: only a type 1 Deploy keeps a person's flag. #3147:
                    // the global setting can add it, also to an archived
                    // generation.
                    foreach (FirmwareApproval::flagsFor(
                        (bool)$firmwareFirst,
                        (int)$TaskType->id,
                        (int)$Task->get('imageID'),
                        (bool)$debug
                    ) as $key => $flag) {
                        $Task->set($key, $flag);
                    }
                    // Task::save() judges the engine of an archived session, so
                    // the task names its session before it is saved.
                    if ($MulticastSession && null !== $MulticastSession->archiveGeneration()) {
                        $Task->set('multicastSessionID', $MulticastSession->get('id'));
                    }
                    if (null !== $archiveGeneration) {
                        if (!isset($StorageNode) || !$StorageNode->isValid()) {
                            throw new DeployRefused(_('No valid storage nodes found'));
                        }
                        $Task->set('archiveGeneration', $archiveGeneration);
                        $archives = new ImageArchiveManager();
                        $sourceImageID = (int)$Task->get('imageID');
                        $sourceNodeID = (int)$StorageNode->get('id');
                        self::$DB->transaction(function () use (
                            $archives,
                            $sourceImageID,
                            $archiveGeneration,
                            $sourceNodeID,
                            $StorageNode,
                            $Task,
                            $Image,
                            $cancelPrior,
                            $diskSelectMode,
                            &$serverFault
                        ): void {
                            self::lockRows([(int)$this->get('id')]);
                            $archive = $archives->lockDeploymentArchive($sourceImageID, $archiveGeneration, $sourceNodeID);
                            // Refuses an unavailable store before $cancelPrior().
                            ImageArchiveManager::deploymentStore($sourceNodeID, $archive);
                            $legacy = ImageArchiveManager::captureSettings($Image);
                            $settings = ImageArchiveManager::partcloneSettings($archive['iaCaptureSettings'], $legacy);
                            if (null === $settings) {
                                throw new DeployRefused(_('The archived generation does not support native unicast deployment'));
                            }
                            // FOS ignores the disk choice for a multiple-disk
                            // image, so the type the boot line sends decides.
                            $imageTypeID = (int)($settings['imageTypeID'] ?? $legacy['imageTypeID']);
                            if (1 === $diskSelectMode
                                && 'mpa' === (new ImageType($imageTypeID))->get('type')
                            ) {
                                throw new DeployRefused(
                                    _('Choosing the target disk at the client does not support a multiple-disk image')
                                );
                            }
                            // The architecture of this generation (#3402).
                            $this->_assertCanRunArch(ImageArchiveManager::settingsArchName($Image, $settings));
                            // A deployment is checked against the manifest. The
                            // main server records a missing one from the archive,
                            // but takes none for an older generation from a
                            // storage node, which has a key of its own (ADR 0059).
                            // There the task could only fail later (#3525). The
                            // main server has a key too (ADR 0063, D15), so a key
                            // on a record of this machine is no storage node.
                            if ('none' !== NodeIdentity::stateOf($sourceNodeID)['state']
                                && !(new ImageManifestFileManager())->hasGeneration($sourceImageID, $archiveGeneration)
                                && !array_filter(
                                    self::_addressesOf($StorageNode),
                                    [FosTlsPin::class, 'ownsAddress']
                                )
                            ) {
                                throw new DeployRefused(
                                    _('FOG has no recorded checksums for this archived generation on its storage node, so it cannot deploy it. Restore the generation as a new image, and deploy that image.')
                                );
                            }
                            $cancelPrior();
                            if (!$Task->save()) {
                                $serverFault = true;
                                throw new \Exception(_('Failed to create task'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                            }
                            $archives->holdForDeployment(
                                $sourceImageID,
                                $archiveGeneration,
                                $sourceNodeID,
                                'task',
                                (int)$Task->get('id'),
                                null,
                                $legacy
                            );
                        });
                    } elseif ($staleTask || $TaskType->isDeploy || ($TaskType->isCapture && $cancelSnapins)) {
                        self::$DB->transaction(static function () use ($cancelPrior, $Task, &$serverFault): void {
                            $cancelPrior();
                            if (!$Task->save()) {
                                $serverFault = true;
                                throw new ServerFault(_('Failed to create task'));
                            }
                        });
                    } elseif (!$Task->save()) {
                        $serverFault = true;
                        throw new \Exception(_('Failed to create task'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                    }
                    $newTask = $Task;
                    $this->set('task', $Task);
                }
                if ($TaskType->isSnapinTask) {
                    if ($deploySnapins === true) {
                        $deploySnapins = -1;
                    }
                    $mac = $this->get('mac');
                    if ($deploySnapins) {
                        $this->_createSnapinTasking(
                            $deploySnapins,
                            $snapinAbortOnFailure,
                            $TaskType->isSnapinTasking,
                            $Task
                        );
                    }
                }
                if ($TaskType->isMulticast) {
                    if ($MulticastSession instanceof MulticastSession
                        && $MulticastSession->isValid()
                    ) {
                        $assoc = true;
                    }
                    if ($assoc) {
                        $stat = (new MulticastSessionAssociation())
                            ->set('msID', $MulticastSession->get('id'))
                            ->set('taskID', $Task->get('id'))
                            ->save();
                        if (!$stat) {
                            $serverFault = true;
                            throw new \Exception(_('Unable to create association'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                        }
                        $newSession = null;
                        // The lasting link to the session (#2259) is written by
                        // MulticastSessionAssociation::save() on the task row.
                    }
                }
            };
            if (null === $guard) {
                $write();
            } else {
                if (null !== $archiveGeneration && $StorageNode instanceof StorageNode) {
                    // A name can need DNS, so not first under the locks.
                    self::_addressesOf($StorageNode);
                }
                $guard($write);
            }
            // Best-effort: a wget-less U-Boot board can only find its
            // task over TFTP (see UbootTftpSync), and this is what
            // closes the gap between queuing and the board being
            // rebooted right after. Never allowed to fail the task
            // itself -- UbootTftpSync::materialize() swallows its own
            // errors, and Service/TaskScheduler.php's reconcile() picks
            // up anything this misses.
            if (null !== $newTask && !$deferArchiveBoot) {
                UbootTftpSync::materialize($this);
            }
            if ($TaskType->id == 14) {
                $Task
                    ->set('stateID', self::getProgressState())
                    ->set('checkInTime', self::storageNow())
                    ->save();
            }
            if (null === $multicastGeneration && ($wol || $TaskType->id == 14)) {
                try {
                    $this->wakeOnLAN();
                } catch (\Throwable $e) {
                    // A Wake-up is only the wake: end its row and report it.
                    if ($TaskType->id == 14) {
                        (new TaskManager())->failTaskRows($Task->get('id'));
                        throw $e;
                    }
                    // Any other task is made and stays queued (#4571). With
                    // the task scheduler on, each pass wakes its host again.
                    self::wakeFailed('Task ' . (int)$Task->get('id') . ' was created,', $e);
                }
            }
            if ($TaskType->id == 14) {
                // The row, with its event and log row (#3409).
                (new TaskManager())->completeTaskRows($Task->get('id'));
                $Task->set('stateID', self::getCompleteState());
                // The host still holds its own live task, not the log row.
                if ($liveTask) {
                    $this->set('task', $liveTask);
                }
            }
        } catch (\Exception $e) {
            // The guard found a task in the way: its caller answers.
            if (null !== $guard && $e instanceof RouteProblem) {
                throw $e;
            }
            if (null !== $guard) {
                // The guard rolled both back.
                $newTask = $newSession = null;
            }
            // A multicast task that did not get its session would sit queued,
            // refuse its host at check-in and block the next task (#3458).
            // Before the session goes: the cancel ends what it finds. A
            // multicast is a Deploy, so the snapin job it cancels is the one
            // this request made; other types can hold an older job.
            if ($newTask && $TaskType->isMulticast && !$newTask->cancel()) {
                self::error(sprintf('%s: %d', _('Unable to cancel task'), (int)$newTask->get('id')));
            }
            // A session made above that no task joined would sit queued with
            // no client; it goes with the failed request.
            if ($newSession instanceof MulticastSession && $newSession->isValid()) {
                $newSession->destroy();
            }
            $errcode = HTTPResponseCodes::HTTP_BAD_REQUEST;
            $message = self::taskFailureText($e, $serverFault);
            $title = _('Create Task Fail');
            $busy = false;
            $refused = $e instanceof DeployRefused
                || (null !== $multicastGeneration && !$serverFault && DeployRefused::isRefusal($e));
            if (null !== $archiveGeneration || null !== $multicastGeneration) {
                if (!$refused) {
                    $errcode = MulticastSession::PORT_LOCK_BUSY === $e->getCode()
                        ? HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
                }
            } else {
                if ($serverFault) {
                    $errcode = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
                }
                // The multicast port lock stayed busy (#2892). The lock is taken
                // before any write above, so nothing was created or canceled, and
                // the same request can succeed in a moment.
                $busy = MulticastSession::PORT_LOCK_BUSY === $e->getCode();
                if ($busy) {
                    $errcode = HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE;
                }
            }
            self::error(sprintf(
                '%s: %s, %s: %s, %s: %s',
                _('Title'),
                $title,
                _('HTML Error Code'),
                $errcode,
                _('Message'),
                $message
            ));
            // Archived admission is used by callers that own the response
            // or an enclosing transaction. Let them handle the refusal.
            if (null !== $archiveGeneration || null !== $multicastGeneration) {
                if ($refused) {
                    throw new DeployRefused($message, $errcode, $e);
                }
                throw new \RuntimeException($message, $errcode, $e);
            }
            // Rethrow for the iPXE boot script, and for any CLI caller:
            // FOGTaskScheduler wraps this call in try/catch and skips the one
            // scheduled task, but the exit below would end the whole daemon.
            if ($isBootMenu || PHP_SAPI === 'cli') {
                // The boot menu asks DeployRefused::isRefusal() what $e was.
                throw new \Exception($message, 0, $e);
            }
            // /api/v2 answers in its own format, from its own handler.
            if (ApiVersion::isV2()) {
                throw new \Exception(
                    $message,
                    $busy ? MulticastSession::PORT_LOCK_BUSY : $errcode
                );
            }
            if ($busy && !headers_sent()) {
                header('Retry-After: 1');
            }
            // The API answers a server fault with its documented error body. The
            // log then holds the cause with the reference of that body.
            if (Route::$apiRequest && HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR === $errcode) {
                if (Problem::genericText() !== $message) {
                    Problem::logInternal($e, 'task create');
                }
                Route::sendResponse($errcode, Problem::internalBody('server.internal'));
            }
            http_response_code($errcode);
            // The generic text asks for a reference, and jsonSend() is not used
            // here.
            $answer = (string)json_encode(
                [
                    'error' => $message,
                    'title' => $title
                ] + (Problem::genericText() === $message
                    ? ['code' => 'server.internal', 'instance' => Problem::instance()]
                    : [])
            );
            // This answer does not pass Route::sendResponse(), which would do
            // both. An open transaction would take the stored answer with it.
            if (Idempotency::owns()) {
                self::$DB->rollBackOpen();
                Idempotency::finish($errcode, $answer);
            }
            echo $answer;
            exit;
        }
        return true;
    }

    /**
     * Locks the host rows until the open transaction ends.
     *
     * A checkout locks the host before the task (#3436). A transaction that
     * cancels or creates a task does the same, or the two can deadlock.
     *
     * @param array $hostIDs The hosts.
     *
     * @return void
     */
    public static function lockRows(array $hostIDs): void
    {
        $hostIDs = self::positiveIntIds($hostIDs);
        if ($hostIDs) {
            // The link is unbuffered: a lock that times out is an error of
            // the fetch, and an unread result blocks the next statement.
            self::$DB->query(
                'SELECT `hostID` FROM `hosts` WHERE `hostID` IN ('
                . implode(',', $hostIDs) . ') ORDER BY `hostID` FOR UPDATE'
            )->fetch('', 'fetch_all')->get();
        }
    }

    /**
     * Creates this host's task in a new archived multicast session.
     *
     * The session, its source and the task are one transaction under the port
     * lock. createImagePackage() leaves the boot file and the Wake-on-LAN to
     * this method, which does them after the commit.
     *
     * @param callable $create Calls createImagePackage() on this host, with
     *                         the guard that it gets, or null.
     * @param bool     $wol    Whether to wake the host.
     * @param callable|null $guard The guard of createImagePackage(). It takes
     *                         the locks around the writes only, so this
     *                         method takes none.
     *
     * @return mixed What createImagePackage() returned.
     */
    public function createArchivedMulticast(callable $create, bool $wol, ?callable $guard = null)
    {
        $made = null !== $guard ? $create($guard) : MulticastSession::withPortLock(
            fn () => self::$DB->transaction(function () use ($create) {
                self::lockRows([(int)$this->get('id')]);
                return $create(null);
            })
        );
        UbootTftpSync::materialize($this);
        if ($wol) {
            try {
                $this->wakeOnLAN();
            } catch (\Throwable $e) {
                // The task is made and stays queued, as in
                // createImagePackage() (#4571).
                self::wakeFailed('The archived multicast task was created,', $e);
            }
        }
        return $made;
    }

    /**
     * The session, when this host can still join it. Joining one that is already
     * transmitting hands the host a partial image while still counting it as
     * part of the session.
     *
     * @param MulticastSession $Session  The session.
     * @param bool             $isByName Whether the caller named it. If not, a
     *                                   new session is the right answer: null.
     *
     * @throws \Exception When the session of that name has started.
     *
     * @return MulticastSession|null
     */
    private static function _openSession(MulticastSession $Session, bool $isByName): ?MulticastSession
    {
        if ($Session->isJoinable()) {
            return $Session;
        }
        if ($isByName) {
            throw new \Exception(
                _('That session has already started')
                . '. '
                . _('It can no longer be joined')
            );
        }
        return null;
    }

    /**
     * Refuses an image architecture this host cannot run.
     *
     * @param string $imageArchName The architecture name; empty is unknown.
     *
     * @throws DeployRefused
     *
     * @return void
     */
    private function _assertCanRunArch(string $imageArchName): void
    {
        $hostArchName = $this->get('arch')->get('name');
        if (!Architecture::canRun($imageArchName, $hostArchName)) {
            throw new DeployRefused(
                sprintf(
                    _('Image is not compatible with this host: image is %1$s, host is %2$s'),
                    $imageArchName,
                    $hostArchName
                )
            );
        }
    }

    /**
     * Refuses an archived generation this host cannot run.
     *
     * The architecture recorded with the generation decides, not the current
     * image's: a recapture can have changed it.
     *
     * @param Image $Image      The image.
     * @param int   $generation The archived generation.
     * @param int   $nodeID     The node that holds the archive.
     *
     * @throws DeployRefused
     *
     * @return void
     */
    public function assertCanRunGeneration(Image $Image, int $generation, int $nodeID): void
    {
        $this->_assertCanRunArch(
            (new ImageArchiveManager())->generationArchName($Image, $generation, $nodeID)
        );
    }

    /**
     * Refuses to join an archived session this host cannot run.
     *
     * The architecture pinned when the session was created decides, not the
     * one the image has now.
     *
     * @param MulticastSession $Session The archived session.
     *
     * @throws DeployRefused
     *
     * @return void
     */
    public function assertCanRunSession(MulticastSession $Session): void
    {
        $this->_assertCanRunArch($Session->archivedArchName());
    }

    /**
     * The open multicast sessions a join by name picks from for this host.
     *
     * This name, not finished. The first of these that has a session wins:
     *  - archived, of the host's image, in the group the host is served from;
     *  - Current, of the host's image, in the group the host is served from;
     *  - archived, of the host's image, in another group;
     *  - archived, of another image, which the join then refuses.
     *
     * In each of these, the sessions that have not started come first.
     *
     * The host's own group comes first, so a session of another site does not
     * take the host away from its own site's session. A session that has
     * ended has no name. So when the archived session ends just before the
     * join, the join starts a new Current session. A caller that must have
     * one generation starts the task with the generation, not with the name.
     *
     * The iPXE menu takes the first one. createImagePackage() takes it only
     * when it is archived, else it reads the Current sessions of the group
     * itself, by the same filter. RouteTasking checks the caller's scope on
     * all of them.
     *
     * The target is resolved as for an archived session, without the deploy
     * policy: an archived session is not judged by the Current copy, and the
     * scope check must not skip a session because of it.
     *
     * @param object $TaskType The task type, as Route::getItem('tasktype')
     *                         returns it.
     * @param string $name     The session name.
     *
     * @throws \Exception When the host has no storage target.
     *
     * @return MulticastSession[]
     */
    public function sessionsByName($TaskType, string $name): array
    {
        $Image = $this->getImage();
        $target = $this->resolveStorageTarget($Image, $TaskType, true, null, true);
        $groupID = (int)$target['node']->get('storagegroupID');
        $imageID = (int)$Image->get('id');
        // A session of another site does not take this host (#3535).
        $archived = array_values(array_filter(MulticastSession::liveArchivedByName($name), function ($session) {
            return MulticastSession::acceptsHost((int)$session->get('id'), (int)$this->get('id'));
        }));
        $sameImage = array_values(array_filter($archived, static function ($session) use ($imageID) {
            return $imageID === (int)$session->get('image');
        }));
        $sameGroup = array_values(array_filter($sameImage, static function ($session) use ($groupID) {
            return $groupID === (int)$session->get('storagegroupID');
        }));
        if ($sameGroup) {
            return $sameGroup;
        }
        $current = [];
        $rows = Route::getList(
            'multicastsession',
            self::namedSessionFilter(
                $name,
                $imageID,
                self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                ),
                $groupID
            )
        );
        foreach (array_filter((array)$rows) as $row) {
            $session = new MulticastSession($row->id);
            if (null === $session->archiveGeneration()
                && MulticastSession::acceptsHost((int)$row->id, (int)$this->get('id'))
            ) {
                $current[] = $session;
            }
        }
        return MulticastSession::openFirst($current) ?: ($sameImage ?: $archived);
    }

    /**
     * Admit an archived selection for registered hosts sharing one image.
     *
     * The browser's shared image is a constraint on the batch. Each host
     * still follows its own native node resolution and gets its own hold.
     * One generation has one archive row, so subsequent hosts re-lock the
     * same archive before writing tasks. Delay client notifications until
     * the transaction commits the complete selection.
     *
     * @param array $hostIDs The already authorized host IDs.
     * @param int $imageID The image selected in the form.
     * @param int $generation The archived generation of that image.
     * @param object $taskType The native task-type record.
     * @param array $options The ordinary Web task options.
     * @param callable|null $guard As for createImagePackage(). The storage
     *                             node of each host is then chosen before it.
     */
    public static function createArchivedBulkDeployments(
        array $hostIDs,
        int $imageID,
        int $generation,
        $taskType,
        array $options,
        ?callable $guard = null
    ): void {
        if (!$hostIDs || $imageID < 1) {
            throw new \Exception(_('All selected hosts must be registered and still share the selected image'));
        }
        sort($hostIDs, SORT_NUMERIC);
        $refused = static function (self $host, \Throwable $e): \RuntimeException {
            $code = $e instanceof DeployRefused
                ? HTTPResponseCodes::HTTP_BAD_REQUEST
                : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            return new \RuntimeException(sprintf('%s: %s', $host->get('name'), $e->getMessage()), $code, $e);
        };
        $targets = [];
        // One node holds a generation (the key iaImageGeneration), so each pick
        // is right without the rows of this batch, which count for its load.
        foreach ($guard ? $hostIDs : [] as $hostID) {
            $host = new self($hostID);
            // The listener gets the type by reference.
            $type = $taskType;
            try {
                $targets[$hostID] = $host->resolveStorageTarget(new Image($imageID), $type, false, $generation);
            } catch (\Throwable $e) {
                throw $refused($host, $e);
            }
            self::_addressesOf($targets[$hostID]['node']);
        }
        $queued = [];
        $create = static function () use ($hostIDs, $imageID, $generation, $taskType, $options, $targets, $refused, &$queued): void {
            self::lockRows($hostIDs);
            foreach ($hostIDs as $hostID) {
                $host = new self($hostID);
                if (!$host->isValid() || $host->get('pending') || $imageID !== (int)$host->get('imageID')) {
                    throw new \Exception(_('All selected hosts must be registered and still share the selected image'));
                }
                if (isset($targets[$hostID])) {
                    $key = self::_targetKey(new Image($imageID), $taskType, false, $generation, false);
                    $host->_storageTargets = [$key => $targets[$hostID]];
                }
                // A refusal rolls back the whole batch; name the host that caused it.
                try {
                    $host->createImagePackage(
                        $taskType,
                        $options['name'],
                        $options['shutdown'],
                        $options['debug'],
                        $options['snapins'],
                        true,
                        $options['username'],
                        '',
                        false,
                        false,
                        false,
                        $options['snapinAbort'],
                        0,
                        0,
                        false,
                        NodeAddress::FAMILY_AUTO,
                        0,
                        $imageID,
                        false,
                        $options['firmwareFirst'],
                        $generation
                    );
                } catch (\Throwable $e) {
                    throw $refused($host, $e);
                }
                $queued[] = $host;
            }
        };
        if (null === $guard) {
            self::$DB->transaction($create);
        } else {
            $guard($create);
        }
        // One SSH session for the batch, as a group task does.
        UbootTftpSync::materializeMany($hostIDs);
        foreach ($queued as $host) {
            if ($options['wol']) {
                try {
                    $host->wakeOnLAN();
                } catch (\Throwable $error) {
                    self::wakeFailed('The archived deploy tasks were created,', $error);
                }
            }
        }
    }
    /**
     * Wakes this host up
     *
     * @return object
     */
    public function wakeOnLAN()
    {
        self::wakeUp($this->getMyMacs());
        // Design 0011, and ADDITIONAL to the line above rather than a
        // replacement for it. wakeUp() reaches every link FOG owns a
        // machine on; this reaches the links it does not, by asking an
        // agent already awake there. Off by default and a no-op when the
        // host has no awake neighbor, which is why it needs no branch
        // here.
        WakeRelay::request($this, 'host wake');
        return $this;
    }
    /**
     * Lower-cases a mac entry, tolerating non-string input.
     *
     * Stringifies scalars and __toString-able objects (e.g. a MACAddress
     * object) and returns an empty string for anything else, so it is safe
     * to use as an array_map callback on PHP 8 where strtolower() would
     * fatal on a non-string argument.
     *
     * @param mixed $mac the mac entry to normalize
     *
     * @return string
     */
    public static function macToLower($mac)
    {
        if (is_scalar($mac)
            || (is_object($mac) && method_exists($mac, '__toString'))
        ) {
            return strtolower((string)$mac);
        }
        return '';
    }
    /**
     * Adds additional macs
     *
     * @param array $addArray the macs to add
     *
     * @return object
     */
    public function addMAC($addArray)
    {
        if (!is_array($addArray)) {
            $addArray = [$addArray];
        }
        $addArray = array_map([self::class, 'macToLower'], $addArray);
        $addArray = self::parseMacList($addArray);
        if ($this->_keepMacOwners) {
            return $this->_addUnheldMacs((array)$addArray, false);
        }
        $insert_fields = ['hostID', 'mac'];
        $insert_values = [];
        foreach ((array)$addArray as &$mac) {
            $insert_values[] = [$this->get('id'), $mac];
            unset($mac);
        }
        if (count($insert_values) > 0) {
            (new MACAddressAssociationManager())
                ->insertBatch(
                    $insert_fields,
                    $insert_values
                );
        }

        return $this;
    }
    /**
     * Adds MACs to a stored host, without one that is reserved just now.
     *
     * A temporary maintenance host can reserve a MAC between the caller's own
     * check and this write (#3146). The write then answers 409 and stores
     * nothing. The host row exists already, so the reserved MAC is left out
     * and the rest is stored. When the reservation is gone again, the write is
     * tried once more. Every other error is thrown as it is.
     *
     * With keepMacOwners(), a MAC that a host has already is not in the answer
     * either: see keptMacs().
     *
     * @param array $macs    the MACs to add
     * @param bool  $pending whether an administrator must approve them
     *
     * @return array the MACs that were added
     */
    public function addUnreservedMacs(array $macs, bool $pending = false): array
    {
        $retried = false;
        while (true) {
            try {
                $pending ? $this->addPendMAC($macs) : $this->addMAC($macs);
                return array_values(array_filter($macs, function ($mac): bool {
                    return !in_array(self::macToLower($mac), $this->_keptMacs, true);
                }));
            } catch (\RuntimeException $e) {
                if (409 !== $e->getCode()) {
                    throw $e;
                }
                $free = array_values(array_filter($macs, static function ($mac): bool {
                    return !self::hasReservedMacs([$mac]);
                }));
                // Nothing to leave out: the reservation ended, or the 409
                // has another reason.
                if (count($free) === count($macs)) {
                    if ($retried) {
                        throw $e;
                    }
                    $retried = true;
                }
                $macs = $free;
            }
        }
    }
    /**
     * Refuses a MAC that another host owns (#2763).
     *
     * One query on hostMAC for the MACs, counting the rows whose host is not
     * this one. A new host has id 0, so any owned MAC refuses. A MAC this
     * host already owns passes: adding it again changes nothing. The
     * exception carries the unique key and the field, never a MAC (#2756).
     *
     * @param array  $macs  the MACs to check
     * @param string $field the request field that carried them
     *
     * @throws DuplicateKey
     * @return void
     */
    public function assertMacsFree(array $macs, $field)
    {
        if (count($this->macsOwnedElsewhere($macs)) > 0) {
            throw DuplicateKey::hostMac($field);
        }
    }
    /**
     * Returns the MACs among $macs that another host owns.
     *
     * One query on hostMAC. A new host has id 0, so any owned MAC counts.
     * A MAC this host already owns is not returned. The MACs come back
     * lower-cased, as parseMacList() normalizes them.
     *
     * A failed read throws. An empty list would say that each MAC is free
     * (#4508).
     *
     * @param array $macs the MACs to check
     *
     * @throws \RuntimeException when the owners cannot be read
     *
     * @return array
     */
    public function macsOwnedElsewhere(array $macs)
    {
        $macs = array_map([self::class, 'macToLower'], $macs);
        $macs = self::parseMacList($macs);
        if (count($macs) < 1) {
            return [];
        }
        $params = [':id' => (int)$this->get('id')];
        $marks = [];
        foreach (array_values($macs) as $i => $mac) {
            $marks[] = ':m' . $i;
            $params[':m' . $i] = (string)$mac;
        }
        $rows = self::$DB
            ->query(
                'SELECT `hmMAC` FROM `hostMAC`'
                . ' WHERE `hmMAC` IN (' . implode(',', $marks) . ')'
                . ' AND `hmHostID` <> :id',
                [],
                $params
            )
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
        if (self::$DB->error) {
            throw new \RuntimeException(
                _('FOG could not check which hosts have these MAC addresses. Please try again.')
            );
        }
        $owned = [];
        foreach ((array)$rows as $row) {
            if (is_array($row) && isset($row['hmMAC'])) {
                $owned[] = strtolower((string)$row['hmMAC']);
            }
        }
        return array_values(array_unique($owned));
    }
    /**
     * Makes this object leave a MAC with the host that has it (#4508).
     *
     * For each host that a registration writes, new or not, and for a new
     * host of an admin. save(), addMAC() and addPendMAC() then write each MAC
     * with a plain INSERT, so no check before the write is needed to protect
     * a MAC. Without this mode they upsert, which moves a MAC that another
     * host has.
     *
     * save() of a new host throws DuplicateKey when another host has its
     * primary MAC, and removes the host it just made: see removeHalfMade().
     * addMAC() and addPendMAC() leave a taken MAC out: see keptMacs().
     *
     * @return object
     */
    public function keepMacOwners()
    {
        $this->_keepMacOwners = true;
        return $this;
    }
    /**
     * The MACs the last addMAC() or addPendMAC() left out, because a host has
     * them already. That host can be this one. Only with keepMacOwners().
     *
     * @return array
     */
    public function keptMacs()
    {
        return $this->_keptMacs;
    }
    /**
     * Adds the other MACs of a new host of an admin: all of them, or a refusal.
     *
     * @param array         $macs    the MACs
     * @param callable|null $fieldOf names the request field of a MAC; without
     *                               it the refusal names `macs`
     *
     * @throws DuplicateKey when another host has one of them
     * @throws \Exception   when a write fails
     *
     * @return object
     */
    public function addMacsOrRefuse(array $macs, ?callable $fieldOf = null)
    {
        $this->keepMacOwners()->addMAC($macs)->_refuseTakenMacs($fieldOf);
        return $this;
    }
    /**
     * addMacsOrRefuse() for an import: a MAC that a temporary maintenance host
     * reserved after the check of the row (#3146) is left out, and does not
     * refuse the row. A MAC that a regular host has does.
     *
     * @param array $macs the MACs
     *
     * @throws DuplicateKey when another regular host has one of them
     * @throws \Exception   when a write fails
     *
     * @return bool whether a reserved MAC was left out
     */
    public function addUnreservedMacsOrRefuse(array $macs)
    {
        $added = $this->keepMacOwners()->addUnreservedMacs($macs);
        $this->_refuseTakenMacs();
        return count($added) + count($this->_keptMacs) < count($macs);
    }
    /**
     * Refuses when the last write left a MAC with another host.
     *
     * @param callable|null $fieldOf names the request field of a MAC
     *
     * @throws DuplicateKey
     *
     * @return void
     */
    private function _refuseTakenMacs(?callable $fieldOf = null)
    {
        $taken = $this->_takenMacs();
        if (count($taken) > 0) {
            throw DuplicateKey::hostMac($fieldOf ? $fieldOf($taken[0]) : 'macs');
        }
    }
    /**
     * keptMacs() without the ones this host has: another host has these.
     *
     * Not a new read of the owners: a transaction does not see the row that
     * another request stored after it began, but the INSERT meets it.
     *
     * @return array
     */
    private function _takenMacs()
    {
        if (count($this->_keptMacs) < 1) {
            return [];
        }
        // Plain SQL: getMyMacs() is limited to the sites of the caller.
        $mine = (array)self::$DB
            ->query(
                'SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = :id',
                [],
                [':id' => (int)$this->get('id')]
            )
            ->fetch(\PDO::FETCH_COLUMN, 'fetch_all')
            ->get();
        return array_values(
            array_diff(
                $this->_keptMacs,
                array_map([self::class, 'macToLower'], $mine)
            )
        );
    }
    /**
     * Removes a new host that could not be completed, unless another request
     * uses it: that one found the host by its name or by a MAC, and its
     * computer was told that it is registered (#4508).
     *
     * The host is locked first. A row that names a host needs that lock too
     * (its foreign key), so none can come between the check and the delete.
     * No deadlock: this holds nothing while it waits for the host, and then
     * it touches only rows of its own. For the same reason it does not call
     * destroy(), whose deletes can read the uncommitted row of a request that
     * waits for this lock. The MACs go with the host: a MAC left behind would
     * refuse the next registration. Once that is committed, _announceRemoved()
     * does the rest of destroy(): the events, and the other rows of a server
     * without the foreign keys.
     *
     * It does not name the host in the audit row of the request, which stays
     * about what it was about.
     *
     * In a transaction, no other request sees the host, so there is nothing to
     * check. It deletes the host all the same: the caller can go on and commit
     * (an import in the transaction of a remote pull). The rest runs after the
     * COMMIT, and not after a rollback: that host never was.
     *
     * The host does not go to Recently Deleted: nobody asked for its delete.
     * An admin can delete it before this does. That delete made its own entry
     * and sent its own events, so nothing is announced again.
     *
     * A failure is logged and not thrown, and keeps the host: a spare host
     * does less harm than a lost one. In a transaction it is thrown, and the
     * transaction cannot commit any more.
     *
     * @throws \Exception when the delete fails in a transaction
     *
     * @return bool whether the host is gone; its id is 0 then
     */
    public function removeHalfMade()
    {
        $id = (int)$this->get('id');
        if ($id < 1) {
            return true;
        }
        $inTransaction = self::$DB->hasActiveTransaction();
        $used = '';
        $gone = false;
        $audience = [];
        try {
            self::$DB->retryTransaction(function () use ($id, $inTransaction, &$used, &$gone, &$audience) {
                $gone = !$inTransaction && !$this->_lockRow($id);
                $used = $inTransaction || $gone ? '' : $this->_usedBy($id);
                if ('' !== $used) {
                    return;
                }
                // Who gets host.deleted: read while the host has its sites.
                $audience = $gone ? [] : EntityEvents::audienceBefore('host', [$id]);
                foreach ($this->_ownRows['hostMAC'] ?? [] as $mac) {
                    // Not when an admin moved it to another host by now.
                    self::$DB->query(
                        'DELETE FROM `hostMAC` WHERE `hmMAC` = :mac AND `hmHostID` = :id',
                        [],
                        [':mac' => $mac, ':id' => $id]
                    );
                }
                self::$DB->query('DELETE FROM `hosts` WHERE `hostID` = :id', [], [':id' => $id]);
            });
        } catch (\Exception $e) {
            if ($inTransaction) {
                // The caller may catch this for one row and go on. It must not
                // commit a host without its MACs.
                throw self::$DB->loseTransaction($e->getMessage());
            }
            $used = $e->getMessage();
        }
        if ('' !== $used) {
            $this->_keptHalfMade = true;
            self::logFault(
                sprintf('Host %d is not complete, and stays: %s', $id, $used)
            );
            return false;
        }
        $Gone = clone $this;
        $this->set('id', 0);
        if ($gone) {
            return true;
        }
        $rest = static function ($committed) use ($Gone, $audience) {
            if ($committed) {
                $Gone->_announceRemoved($audience);
            }
        };
        if (!PDODB::afterTransaction($rest)) {
            $rest(true);
        }
        return true;
    }
    /**
     * What destroy() does besides the delete of the row, for a host that
     * removeHalfMade() deleted: the history line, the events, and the rows
     * that a server without the foreign keys still has.
     *
     * A failure is logged: the host is gone, and that stands.
     *
     * @param array $audience EntityEvents::audienceBefore() of the host
     *
     * @return void
     */
    private function _announceRemoved(array $audience)
    {
        try {
            self::logHistory(
                sprintf('%s: %s', _('Removed a new host that could not be completed'), $this->get('name')),
                [
                    'type' => History::TYPE_DELETE,
                    'subjectType' => 'host',
                    'subjectID' => (int)$this->get('id'),
                    'subjectLabel' => (string)$this->get('name')
                ]
            );
            Route::hostRemoved($this, $audience);
        } catch (\Exception $e) {
            self::logFault($e->getMessage());
        }
    }
    /**
     * What a person reads about a host that removeHalfMade() left.
     *
     * True for both reasons: another request uses it, or the delete failed.
     *
     * @return string
     */
    public function keptHalfMadeText()
    {
        return _('The new host stays, because FOG could not remove it safely. Check it in the host list.');
    }
    /**
     * Whether removeHalfMade() left the host.
     *
     * @return bool
     */
    public function isKeptHalfMade()
    {
        return $this->_keptHalfMade;
    }
    /**
     * Notes a row of USED_BY that the request itself wrote for this host.
     *
     * @param string $table the table
     * @param mixed  $key   the value of its key column
     *
     * @return void
     */
    public function noteOwnRow($table, $key)
    {
        $this->_ownRows[$table][] = (string)$key;
    }
    /**
     * Locks the row of the host.
     *
     * @param int $id the host
     *
     * @return bool false when another request deleted it
     */
    private function _lockRow($id)
    {
        $rows = self::$DB
            ->query('SELECT `hostID` FROM `hosts` WHERE `hostID` = :id FOR UPDATE', [], [':id' => $id])
            ->fetch(\PDO::FETCH_COLUMN, 'fetch_all')
            ->get();
        return count((array)$rows) > 0;
    }
    /**
     * Looks for a row that names the host and that this object did not write.
     *
     * After _lockRow(), the first read of the transaction, so these reads see
     * each row that is stored by then.
     *
     * @param int $id the host
     *
     * @return string '' for none, else the table of the row, as a sentence
     */
    private function _usedBy($id)
    {
        foreach (self::USED_BY as $table => list($host, $key)) {
            $keys = (array)self::$DB
                ->query("SELECT `$key` FROM `$table` WHERE `$host` = :id", [], [':id' => $id])
                ->fetch(\PDO::FETCH_COLUMN, 'fetch_all')
                ->get();
            // One spelling: hmMAC does not depend on case.
            $own = array_map('strtolower', array_map('strval', $this->_ownRows[$table] ?? []));
            if (count(array_diff(array_map('strtolower', array_map('strval', $keys)), $own)) > 0) {
                return "another request stored a row for it in $table";
            }
        }
        return '';
    }
    /**
     * Stores one MAC on this new host, and never takes it from another one.
     *
     * Another request can find the new host by its name and store the MAC
     * there first, for an admin to approve (#4508). That row is the one this
     * request wants. As the primary MAC it becomes what this request stores,
     * primary and approved. An additional MAC stays as it is.
     *
     * The row is locked while its owner is read. No deadlock: nothing else is
     * locked, and the change does not touch a foreign key.
     *
     * @param mixed $mac     the MAC
     * @param bool  $primary whether it is the primary MAC
     *
     * @throws DuplicateKey      when another host has the MAC
     * @throws \RuntimeException 409 when a temporary maintenance host reserved
     *                           it (#3146) or its lock does not come free, 503
     *                           when that check fails
     *
     * @return bool false when the write failed
     */
    public function storeMac($mac, $primary)
    {
        try {
            return $this->_insertMac($mac, ['primary' => $primary ? '1' : '0']);
        } catch (DuplicateKey $e) {
            if (self::$DB->hasActiveTransaction()) {
                // No other request sees this host yet, so another one has it.
                throw $e;
            }
            $duplicate = $e;
        }
        try {
            $mine = self::$DB->retryTransaction(function () use ($mac, $primary) {
                $owner = self::$DB
                    ->query(
                        'SELECT `hmHostID` FROM `hostMAC` WHERE `hmMAC` = :mac FOR UPDATE',
                        [],
                        [':mac' => (string)$mac]
                    )
                    ->fetch(\PDO::FETCH_COLUMN, 'fetch_all')
                    ->get();
                if ((int)(((array)$owner)[0] ?? 0) !== (int)$this->get('id')) {
                    return false;
                }
                if ($primary) {
                    self::$DB->query(
                        "UPDATE `hostMAC` SET `hmPrimary` = '1', `hmPending` = '0' WHERE `hmMAC` = :mac",
                        [],
                        [':mac' => (string)$mac]
                    );
                }
                return true;
            });
        } catch (\Exception $e) {
            self::logFault($e->getMessage());
            return false;
        }
        if (!$mine) {
            throw $duplicate;
        }
        return true;
    }
    /**
     * Stores one MAC on this host with a plain INSERT.
     *
     * @param mixed $mac    the MAC
     * @param array $fields more fields of the row
     *
     * @throws DuplicateKey      when a host has the MAC, this one included
     * @throws \RuntimeException as storeMac()
     *
     * @return bool false when the write failed
     */
    private function _insertMac($mac, array $fields)
    {
        $Row = (new MACAddressAssociation())
            ->set('hostID', $this->get('id'))
            ->set('mac', (string)$mac)
            ->plainInsert();
        foreach ($fields as $field => $value) {
            $Row->set($field, $value);
        }
        $saved = (bool)$Row->save();
        if ($saved) {
            $this->noteOwnRow('hostMAC', $mac);
        }
        return $saved;
    }
    /**
     * save()'s write of the primary MAC with keepMacOwners().
     *
     * @param bool $isNew whether this save made the host row
     *
     * @throws DuplicateKey      when another host has the MAC of a new host
     * @throws \RuntimeException when the check for a reserved MAC fails (#3146)
     *
     * @return bool false when the write failed
     */
    private function _saveUnheldPrimary($isNew)
    {
        if (!array_key_exists('mac', $this->data)) {
            return true;
        }
        if (!$isNew) {
            try {
                return $this->_insertMac($this->get('mac'), ['primary' => '1']);
            } catch (DuplicateKey $e) {
                // The row of this host, or a MAC that an admin just moved.
                return true;
            }
        }
        try {
            $saved = $this->storeMac($this->get('mac'), true);
        } catch (\Exception $e) {
            $this->removeHalfMade();
            throw $e;
        }
        if (!$saved) {
            $this->removeHalfMade();
        }
        return $saved;
    }
    /**
     * addMAC() and addPendMAC() with keepMacOwners().
     *
     * @param array $macs    the MACs, from parseMacList()
     * @param bool  $pending whether an admin must approve them
     *
     * @throws \Exception when a write fails
     *
     * @return object
     */
    private function _addUnheldMacs(array $macs, $pending)
    {
        $this->_keptMacs = [];
        foreach ($macs as $mac) {
            if (in_array((string)$mac, $this->_ownRows['hostMAC'] ?? [], true)) {
                // Stored by the first try of addUnreservedMacs().
                continue;
            }
            try {
                $saved = $this->_insertMac($mac, ['pending' => $pending ? '1' : '0']);
            } catch (DuplicateKey $e) {
                $this->_keptMacs[] = (string)$mac;
                continue;
            }
            if (!$saved) {
                throw new \Exception(_('A MAC address could not be stored.'));
            }
        }
        return $this;
    }
    /**
     * Removes additional macs
     *
     * @param array $removeArray the macs to remove
     *
     * @return object
     */
    public function removeMAC($removeArray)
    {
        Route::deletemass(
            'macaddressassociation',
            [
                'hostID' => $this->get('id'),
                'mac' => (array)$removeArray
            ]
        );
        return $this;
    }
    /**
     * Adds primary mac
     *
     * @param string $mac the mac to make as primary
     *
     * @return object
     */
    public function addPriMAC($mac)
    {
        $mac = self::parseMacList($mac);
        $count = count($mac ?: []);
        if ($count < 1) {
            throw new \Exception(_('No viable macs to use'));
        }
        if (is_array($mac) && $count > 0) {
            $mac = array_shift($mac);
        }
        $host = $mac->getHost();
        // Another host only: this host's own additional MAC may become its
        // primary (#2763).
        if ($host instanceof Host && $host->isValid()
            && (int)$host->get('id') !== (int)$this->get('id')
        ) {
            // A DuplicateKey is an \Exception, so a caller that catches
            // \Exception still does. Route answers it as 409 (#2763).
            throw DuplicateKey::hostMac('mac');
        }
        return $this->set('mac', $mac);
    }
    /**
     * Adds pending mac
     *
     * @param string|array[] $mac the mac to add
     *
     * @return obect
     */
    public function addPendMAC($mac)
    {
        if (!is_array($mac)) {
            $mac = [$mac];
        }
        $mac = array_map([self::class, 'macToLower'], $mac);
        $mac = self::parseMacList($mac);
        if ($this->_keepMacOwners) {
            return $this->_addUnheldMacs((array)$mac, true);
        }
        $insert_fields = ['hostID', 'mac', 'pending'];
        $insert_values = [];
        foreach ((array)$mac as &$m) {
            $insert_values[] = [$this->get('id'), $m, '1'];
            unset($m);
        }
        if (count($insert_values) > 0) {
            (new MACAddressAssociationManager())
                ->insertBatch(
                    $insert_fields,
                    $insert_values
                );
        }

        return $this;
    }
    /**
     * Adds printers to the host
     *
     * @param array $addArray the printers to add
     *
     * @return object
     */
    public function addPrinter($addArray)
    {
        return $this->addRemItem(
            'printers',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes printers from the host
     *
     * @param array $removeArray the printers to remove
     *
     * @return object
     */
    public function removePrinter($removeArray)
    {
        return $this->addRemItem(
            'printers',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Adds snapins to the host
     *
     * @param array $addArray the snapins to add
     *
     * @throws Exception
     * @return object
     */
    public function addSnapin($addArray)
    {
        $limit = self::getSetting('FOG_SNAPIN_LIMIT');
        if ($limit > 0) {
            $snapinCount = Route::getCount(
                'snapin',
                ['id' => $this->get('snapins')]
            );
            if ($snapinCount >= $limit || count($addArray) > $limit) {
                $limitstr = sprintf(
                    '%s%s %s',
                    _('snapin'),
                    $limit == 1 ? '' : 's',
                    _('per host')
                );
                throw new \Exception(
                    sprintf(
                        '%s %d %s',
                        _('You are only allowed to assign'),
                        $limit,
                        $limitstr
                    )
                );
            }
        }
        // Staged in-memory here; the snapinAssoc rows (and their run-order
        // sequence) are persisted in save() via assocSetter()/appendSnapinSequence().
        return $this->addRemItem(
            'snapins',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes snapins from the host
     *
     * @param array $removeArray the snapins to remove
     *
     * @return object
     */
    public function removeSnapin($removeArray)
    {
        return $this->addRemItem(
            'snapins',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Adds software to the host.
     *
     * Staged in-memory here; the softwareAssoc rows (and their run-order
     * sequence) are persisted in save() via
     * assocSetter()/appendSoftwareSequence().
     *
     * @param array $addArray the software ids to add
     *
     * @return object
     */
    public function addSoftware($addArray)
    {
        return $this->addRemItem(
            'softwares',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes software from the host.
     *
     * @param array $removeArray the software ids to remove
     *
     * @return object
     */
    public function removeSoftware($removeArray)
    {
        return $this->addRemItem(
            'softwares',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Assigns a run-order sequence to any snapin associations that do
     * not have one yet, placing newly added snapins after existing ones.
     *
     * Static and host-id-parameterized rather than an instance method so a
     * caller that already knows the host id does not have to construct (and
     * fully load) a Host just to sequence its rows. Group::addSnapin() is
     * that caller: it writes snapinAssoc rows for every member host with a
     * direct insertBatch, which cannot carry the sequence itself -- the
     * batch upserts on the (saHostID, saSnapinID) unique key, so including
     * sequence would overwrite the deliberate ordering of any snapin the
     * host already had.
     *
     * @param int $hostID the host whose unsequenced rows to number
     *
     * @return void
     */
    public static function appendSnapinSequence($hostID)
    {
        $hostID = (int)$hostID;
        if ($hostID < 1) {
            return;
        }
        $associations = Route::getList(
            'snapinassociation',
            ['hostID' => $hostID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($associations as $association) {
            $sequence = (int)$association->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $association->snapinID;
            }
        }
        foreach ($unsequenced as $snapinID) {
            (new SnapinAssociationManager())
                ->update(
                    [
                        'hostID' => $hostID,
                        'snapinID' => $snapinID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
    }
    /**
     * Sets the run order of the host's snapins from an ordered list of
     * snapin ids (first id runs first).
     *
     * @param array $snapinIDs the ordered snapin ids
     *
     * @return object
     */
    public function setSnapinOrder($snapinIDs)
    {
        $sequence = 0;
        foreach ((array)$snapinIDs as $snapinID) {
            $snapinID = (int)$snapinID;
            if ($snapinID < 1) {
                continue;
            }
            ++$sequence;
            (new SnapinAssociationManager())
                ->update(
                    [
                        'hostID' => $this->get('id'),
                        'snapinID' => $snapinID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
        return $this;
    }
    /**
     * Assigns a run-order sequence to any software associations that do
     * not have one yet, placing newly added software after existing ones.
     *
     * Mirrors appendSnapinSequence() above over softwareAssoc/swaSequence.
     *
     * @param int $hostID the host whose unsequenced rows to number
     *
     * @return void
     */
    public static function appendSoftwareSequence($hostID)
    {
        $hostID = (int)$hostID;
        if ($hostID < 1) {
            return;
        }
        $associations = Route::getList(
            'softwareassociation',
            ['hostID' => $hostID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($associations as $association) {
            $sequence = (int)$association->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $association->softwareID;
            }
        }
        foreach ($unsequenced as $softwareID) {
            (new SoftwareAssociationManager())
                ->update(
                    [
                        'hostID' => $hostID,
                        'softwareID' => $softwareID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
    }
    /**
     * Adds bundles to the host (#2707).
     *
     * Staged in-memory like addSoftware(); save() persists the rows. No
     * scope call: the host edit is already gated on the host being in scope.
     *
     * @param array $addArray the bundle ids to add
     *
     * @return object
     */
    public function addBundles($addArray)
    {
        return $this->addRemItem(
            'bundles',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes bundles from the host.
     *
     * @param array $removeArray the bundle ids to remove
     *
     * @return object
     */
    public function removeBundles($removeArray)
    {
        $this->assertUnlinkInScope();
        return $this->addRemItem(
            'bundles',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Refuses unlinking a bundle from this host when it is outside the
     * user's sites (#2707).
     *
     * Unlinking an out-of-scope grantor would defeat the bundle lock. The
     * answer is a 404, with the text the reference check uses, so a hidden
     * host is not confirmed.
     *
     * @throws \Exception code 404 when the host is out of scope
     *
     * @return void
     */
    public function assertUnlinkInScope()
    {
        if (!Authorization::objectInScope('host', (int)$this->get('id'))) {
            throw new \Exception(
                _('A referenced object does not exist.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
    }
    /**
     * Numbers any of the host's bundle grants that have no sequence yet.
     *
     * Mirrors appendSoftwareSequence() over bundleAssoc/baSequence.
     *
     * @param int $hostID the host whose unsequenced rows to number
     *
     * @return void
     */
    public static function appendBundleSequence($hostID)
    {
        $hostID = (int)$hostID;
        if ($hostID < 1) {
            return;
        }
        $associations = Route::getList(
            'bundleassociation',
            ['hostID' => $hostID],
            'AND',
            'sequence'
        );
        $maxSequence = 0;
        $unsequenced = [];
        foreach ($associations as $association) {
            $sequence = (int)$association->sequence;
            if ($sequence > 0) {
                $maxSequence = max($maxSequence, $sequence);
            } else {
                $unsequenced[] = $association->bundleID;
            }
        }
        foreach ($unsequenced as $bundleID) {
            (new BundleAssociationManager())
                ->update(
                    [
                        'hostID' => $hostID,
                        'bundleID' => $bundleID
                    ],
                    '',
                    ['sequence' => ++$maxSequence]
                );
        }
    }
    /**
     * Sets the run order of the host's bundle grants from an ordered list of
     * bundle ids (first id runs first). Writes only this host's rows.
     *
     * Mirrors setSnapinOrder() above over bundleAssoc/baSequence.
     *
     * @param array $bundleIDs the ordered bundle ids
     *
     * @return object
     */
    public function setBundleOrder($bundleIDs)
    {
        $hostID = (int)$this->get('id');
        if ($hostID < 1) {
            return $this;
        }
        $sequence = 0;
        foreach ((array)$bundleIDs as $bundleID) {
            $bundleID = (int)$bundleID;
            if ($bundleID < 1) {
                continue;
            }
            ++$sequence;
            (new BundleAssociationManager())
                ->update(
                    [
                        'hostID' => $hostID,
                        'bundleID' => $bundleID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
        return $this;
    }
    /**
     * Sets the run order of the host's software from an ordered list of
     * software ids (first id runs first).
     *
     * Mirrors setSnapinOrder() above.
     *
     * @param array $softwareIDs the ordered software ids
     *
     * @return object
     */
    public function setSoftwareOrder($softwareIDs)
    {
        $sequence = 0;
        foreach ((array)$softwareIDs as $softwareID) {
            $softwareID = (int)$softwareID;
            if ($softwareID < 1) {
                continue;
            }
            ++$sequence;
            (new SoftwareAssociationManager())
                ->update(
                    [
                        'hostID' => $this->get('id'),
                        'softwareID' => $softwareID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
        return $this;
    }
    /**
     * Sets the per-host Present/Absent override on software links.
     *
     * '' clears the override (swaState NULL: use the entry's own state);
     * 'present' or 'absent' sets it. Anything else is ignored. The update is
     * keyed on hostID + softwareID, so only a link that already exists is
     * touched; no row is created here.
     *
     * @param array $states softwareID => '' | 'present' | 'absent'
     *
     * @return object
     */
    public function setSoftwareStates($states)
    {
        foreach ((array)$states as $softwareID => $given) {
            $softwareID = (int)$softwareID;
            if ($softwareID < 1 || !is_string($given)) {
                continue;
            }
            $state = '' === $given ? null : Software::linkState($given);
            if (null === $state && '' !== $given) {
                continue;
            }
            (new SoftwareAssociationManager())
                ->update(
                    [
                        'hostID' => $this->get('id'),
                        'softwareID' => $softwareID
                    ],
                    '',
                    ['state' => $state]
                );
        }
        return $this;
    }
    /**
     * The module ids this host has STATED a state for.
     *
     * ADR 0038 gives a module three states on a host: a row with msState 1
     * (on), a row with msState 0 (off, and it beats every group grant), and
     * no row at all (unstated -- a group may grant it, and the module's
     * default decides otherwise). loadModules() answers the middle question
     * only.
     *
     * @param int      $hostID The host.
     * @param int|null $state  1, 0, or null for either.
     *
     * @return array int module ids
     */
    public static function statedModuleIDs($hostID, $state = null)
    {
        $hostID = (int)$hostID;
        if ($hostID < 1) {
            return [];
        }
        $find = ['hostID' => $hostID];
        if (null !== $state) {
            $find['state'] = (int)$state;
        }

        return array_map(
            'intval',
            (array)Route::getIds('moduleassociation', $find, 'moduleID')
        );
    }
    /**
     * Writes a module's state on this host, or clears it.
     *
     * The tri-state half of ADR 0038's module rule. Deliberately NOT routed
     * through addModule()/removeModule(): those go through the `modules`
     * array and assocSetter, which has no vocabulary for a row that exists
     * and means OFF -- it can only insert a row or delete one. Writing
     * msState directly is the only way to express the third state, and
     * leaving `modules` untouched is what keeps save() from re-running that
     * diff over a value this method already settled.
     *
     * @param array    $moduleIDs The modules to write.
     * @param int|null $state     1 for on, 0 for off, null to clear the row
     *                            and leave the module unstated.
     *
     * @return object
     */
    public function setModuleState($moduleIDs, $state)
    {
        $hostID = (int)$this->get('id');
        $ids = [];
        foreach ((array)$moduleIDs as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($hostID < 1 || !count($ids)) {
            return $this;
        }
        if (null === $state) {
            Route::deletemass(
                'moduleassociation',
                ['hostID' => $hostID, 'moduleID' => array_values($ids)]
            );

            return $this;
        }
        $state = (int)$state ? 1 : 0;
        // One call covers both creating the row and flipping an existing
        // one, because save() emits
        //
        //   INSERT INTO `moduleStatusByHost` (...) VALUES (...)
        //   ON DUPLICATE KEY UPDATE ... `msState`=VALUES(`msState`)
        //
        // and UNIQUE (msHostID, msModuleID) is what makes that fire. So
        // turning ON to OFF is the same statement as stating it for the
        // first time, and no read is needed to tell the two apart.
        foreach ($ids as $id) {
            (new ModuleAssociation())
                ->set('hostID', $hostID)
                ->set('moduleID', $id)
                ->set('state', $state)
                ->save();
        }

        return $this;
    }
    /**
     * Adds modules to the host
     *
     * @param array $addArray the modules to add
     *
     * @return object
     */
    public function addModule($addArray)
    {
        return $this->addRemItem(
            'modules',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes modules from the host
     *
     * @param array $removeArray the modules to remove
     *
     * @return object
     */
    public function removeModule($removeArray)
    {
        return $this->addRemItem(
            'modules',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Adds powermanagement tasks to the host
     *
     * @param array $addArray the powermanagement tasks to add
     *
     * @return object
     */
    public function addPowerManagement($addArray)
    {
        return $this->addRemItem(
            'powermanagementtasks',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes powermanagement tasks from the host
     *
     * @param array $removeArray the powermanagement tasks to remove
     *
     * @return object
     */
    public function removePowerManagement($removeArray)
    {
        return $this->addRemItem(
            'powermanagementtasks',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Returns the macs
     *
     * @param bool $justme should only return this or all macs
     *
     * @return array
     */
    public function getMyMacs($justme = true)
    {
        $find = [];
        if ($justme) {
            $find = ['hostID' => $this->get('id')];
        }
        return Route::getIds('macaddressassociation', $find, 'mac');
    }
    /**
     * Sets the ignore status of a mac for either image or client ignore
     *
     * @param array $imageIgnore  to ignore for imaging
     * @param array $clientIgnore to ignore for client
     *
     * @return object
     */
    public function ignore($imageIgnore, $clientIgnore)
    {
        $MyMACs = $this->getMyMacs();
        $myMACs = $igMACs = $cgMACs = [];
        $macaddress = function ($mac) {
            if (!$mac instanceof MACAddress) {
                $mac = new MACAddress($mac);
            }
            if (!$mac->isValid()) {
                return;
            }
            return $mac->__toString();
        };
        $myMACs = array_map($macaddress, (array)$MyMACs);
        $igMACs = array_map($macaddress, (array)$imageIgnore);
        $cgMACs = array_map($macaddress, (array)$clientIgnore);
        $myMACs = array_filter($myMACs);
        $igMACs = array_filter($igMACs);
        $cgMACs = array_filter($cgMACs);
        $myMACs = array_unique($myMACs);
        $igMACs = array_unique($igMACs);
        $cgMACs = array_unique($cgMACs);
        (new MACAddressAssociationManager())
            ->update(
                [
                    'mac' => array_diff(
                        (array)$myMACs,
                        (array)$igMACs
                    ),
                    'hostID' => $this->get('id')
                ],
                '',
                ['imageIgnore' => 0]
            );
        (new MACAddressAssociationManager())
            ->update(
                [
                    'mac' => array_diff(
                        (array)$myMACs,
                        (array)$cgMACs
                    ),
                    'hostID'=>$this->get('id')
                ],
                '',
                ['clientIgnore' => 0]
            );
        if (count($igMACs) > 0) {
            (new MACAddressAssociationManager())
                ->update(
                    [
                        'mac' => $igMACs,
                        'hostID' => $this->get('id')
                    ],
                    '',
                    ['imageIgnore' => 1]
                );
        }
        if (count($cgMACs) > 0) {
            (new MACAddressAssociationManager())
                ->update(
                    [
                        'mac' => $cgMACs,
                        'hostID'=>$this->get('id')
                    ],
                    '',
                    ['clientIgnore' => 1]
                );
        }
    }
    /**
     * Adds host to the selected group
     * alias to addHost method
     *
     * @param array $addArray the groups to add
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->addHost($addArray);
    }
    /**
     * Removes host from the selected group
     * alias to removeHost method
     *
     * @param array $removeArray the groups to remove
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->removeHost($removeArray);
    }
    /**
     * Adds host to the selected group
     *
     * @param array $addArray the groups to add
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'groups',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes host from the selected group
     *
     * @param array $removeArray the groups to remove
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'groups',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Tells if the mac is client ignored
     *
     * @param string $mac the mac to test
     *
     * @return string
     */
    public function clientMacCheck($mac = false)
    {
        if ($mac) {
            if (!$mac instanceof MACAddress) {
                $mac = new MACAddress($mac);
            }
            if ($mac->isClientIgnored()) {
                return ' checked';
            }
            return '';
        }
        return $this->get('mac')->isClientIgnored() ? ' checked' : '';
    }
    /**
     * Tells if the mac is image ignored
     *
     * @param string $mac the mac to test
     *
     * @return string
     */
    public function imageMacCheck($mac = false)
    {
        if ($mac) {
            if (!$mac instanceof MACAddress) {
                $mac = new MACAddress($mac);
            }
            if ($mac->isImageIgnored()) {
                return ' checked';
            }
            return '';
        }
        return $this->get('mac')->isImageIgnored() ? ' checked' : '';
    }
    /**
     * Sets the host settings for AD (mainly)
     *
     * @param mixed  $useAD      whether to perform joins
     * @param string $domain     the domain to associate
     * @param string $ou         the ou to bind to
     * @param string $user       the user to perform join with
     * @param string $pass       the pass to perform join with
     * @param bool   $override   should the host fields override whats passed
     * @param bool   $nosave     should we save automatically
     * @param string $productKey the product key for the host to activate
     *
     * @return object
     */
    public function setAD(
        $useAD = '',
        $domain = '',
        $ou = '',
        $user = '',
        $pass = '',
        $override = false,
        $nosave = false,
        $productKey = ''
    ) {
        $adpasspat = "/^\*{32}$/";
        $pass = (preg_match($adpasspat, $pass) ? $this->get('ADPass') : $pass);
        if ($this->get('id')) {
            if (!$override) {
                if (empty($useAD)) {
                    $useAD = $this->get('useAD');
                }
                if (empty($domain)) {
                    $domain = trim($this->get('ADDomain'));
                }
                if (empty($ou)) {
                    $ou = trim($this->get('ADOU'));
                }
                if (empty($user)) {
                    $user = trim($this->get('ADUser'));
                }
                if (empty($pass)) {
                    $pass = trim($this->get('ADPass'));
                }
                if (empty($productKey)) {
                    $productKey = trim($this->get('productKey'));
                }
            }
        }
        if ($pass) {
            $pass = trim($pass);
        }
        return $this
            ->set('useAD', $useAD)
            ->set('ADDomain', trim($domain))
            ->set('ADOU', trim($ou))
            ->set('ADUser', trim($user))
            ->set('ADPass', $pass)
            ->set('productKey', trim($productKey));
    }
    /**
     * Returns the hosts image object
     *
     * @return Image
     */
    public function getImage()
    {
        return $this->get('imagename');
    }
    /**
     * Returns the hosts image name
     *
     * @return string
     */
    public function getImageName()
    {
        return $this
            ->get('imagename')
            ->get('name');
    }
    /**
     * Returns the hosts image os name
     *
     * @return string
     */
    public function getOS()
    {
        return $this->getImage()->getOS()->get('name');
    }
    /**
     * Returns the hosts architecture object
     *
     * Named accessor for the same reason getImage() and getOS() are ones:
     * Route::getter() calls it alongside getImageType()/getOS()/
     * getStorageGroup() on its neighboring lines. It was written there
     * before it existed here, which is the fatal that led to this. The value
     * comes from loadArch(), not from a join.
     *
     * @return Architecture
     */
    public function getArch()
    {
        return $this->get('arch');
    }
    /**
     * Returns the snapinjob
     *
     * @return SnapinJob
     */
    public function getActiveSnapinJob()
    {
        return $this->get('snapinjob');
    }
}
