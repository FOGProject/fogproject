<?php
/**
 * Issues and finds the single-use boot token of a hostless task.
 *
 * PHP version 7.4+
 *
 * @category BootToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Exception\DeployRefused;
use FOG\Items\Architecture;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\MulticastSessionAssociation;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Net\TaskBootArm;
use FOG\Service\NodeWrites;
use FOG\Util\WimEdition;

/**
 * Issues and finds the single-use boot token of a hostless task.
 *
 * A deploy or multicast join from the iPXE menu, by a host that is
 * unregistered or pending, is a real Task with no host (taskHostID NULL). It
 * carries the MAC the machine booted with and the menu user. FOS has no host
 * row to be found by, so the boot menu hands it a token on the kernel command
 * line (`fogtoken=<raw>`) and FOS sends it back on every report (forum 18086).
 * The FOG WinPE script reads it in fog.ini, for the deploy of a WIM image
 * (#3576).
 *
 * The raw token is bin2hex(random_bytes(32)). Only sha256 of it is stored
 * (tasks.taskTokenHash, indexed), so a database read does not give a usable
 * token. The token is single-use in scope, not in count: it finds exactly one
 * active hostless task, and only from a request that also names that task's
 * MAC. When the task leaves the active states, or its row is deleted, the
 * token finds nothing, and a report that still carries it is refused: see
 * resolve() (#3877, #3898).
 *
 * @category BootToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootToken extends FOGBase
{
    /**
     * The name of the kernel argument, of the POST/GET field and of the key
     * in fog.ini.
     *
     * @var string
     */
    const FIELD = 'fogtoken';
    const NO_REPORT_AGE = '-24 hours';

    /** Generate a native boot proof, returned to the booting client once. */
    public static function newProof(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Issues a hostless Queued task and returns the raw token.
     *
     * The task starts Queued, not In-Progress: the slot count in
     * StorageNode counts In-Progress tasks against maxClients, and a task
     * FOS has not yet checked in must not hold a slot (it would deadlock).
     * FOS moves it to In-Progress at check-in.
     *
     * @param TaskType              $TaskType  the task type, 1 or 8.
     * @param Image                 $Image     the image to deploy.
     * @param StorageNode           $StorageNode the node the menu picked.
     * @param string                $mac       the MAC the machine booted with.
     * @param string                $createdBy the menu user.
     * @param MulticastSession|null $mc        the session being joined, which
     *                                         gets an association row.
     * @param string                $bootIp    the IP that booted it
     *                                         (REMOTE_ADDR), which owns the
     *                                         task's FOS secrets (#2607).
     * @param bool                  $shutdown  shut down after the deploy: the
     *                                         flag of the hardware model
     *                                         (#3584), or every source of it
     *                                         for a WIM task (#3576). A node
     *                                         does not send it: both start on
     *                                         the main server.
     * @param array                 $wim       fields of a WIM task (#3576):
     *                                         diskselect and the keys of
     *                                         WimEdition::TASK_FIELDS. Any
     *                                         other key issues nothing. A node
     *                                         does not send it: a WIM deploy
     *                                         starts on the main server.
     *
     * @return string|null the raw token, or null if no task was saved.
     */
    public static function issue(
        $TaskType,
        $Image,
        $StorageNode,
        $mac,
        $createdBy,
        $mc = null,
        $bootIp = '',
        $shutdown = false,
        array $wim = []
    ) {
        try {
            $unknown = array_diff_key($wim, ['diskselect' => 0] + WimEdition::TASK_FIELDS);
            if ([] !== $unknown) {
                throw new \InvalidArgumentException('Not a field of a WIM task: ' . implode(', ', array_keys($unknown)));
            }
            $mac = strtolower(trim((string)$mac));
            // A storage node writes nothing (#2988, ADR 0062). It sends the
            // type, the image, the node, the MAC, the menu user, the session
            // and the booting address. The main server saves the task, mints
            // the token and answers the raw token once. A refusal or no
            // answer returns null: the machine boots without a token, as it
            // does when the task cannot be saved.
            if (NodeWrites::route(
                [
                    'op' => 'bootToken',
                    'type' => (int)$TaskType->get('id'),
                    'image' => (int)$Image->get('id'),
                    'node' => (int)$StorageNode->get('id'),
                    'mc' => $mc && $mc->isValid() ? (int)$mc->get('id') : 0,
                    'mac' => $mac,
                    'who' => mb_substr((string)$createdBy, 0, 200),
                    'ip' => (string)$bootIp,
                ],
                $result
            ) === false) {
                return NodeWrites::accepted($result)
                    && is_string($result['token'] ?? null)
                    && 1 === preg_match('/^[0-9a-f]{64}$/', $result['token'])
                    ? $result['token']
                    : null;
            }
            $raw = self::newProof();
            $Task = self::_hostlessTask($TaskType, $Image, $StorageNode, $mac, (string)$createdBy, $raw);
            // The task flag matches what the kernel line carried for the
            // session. TaskQueue::checkout() sends the flag to FOS, so an
            // unset flag would turn a session's power-off into a reboot
            // (#2286). A hardware model sets it the same way (#3584).
            if ($shutdown) {
                $Task->set('shutdown', 1);
            }
            foreach ($wim as $field => $value) {
                $Task->set($field, $value);
            }
            if ($mc && $mc->isValid()) {
                $Task->set('shutdown', $mc->get('shutdown') ? 1 : 0);
                // Task::save() judges the engine of an archived session, so
                // the task names its session before it is saved.
                if (null !== $mc->archiveGeneration()) {
                    $Task->set('multicastSessionID', $mc->get('id'));
                }
            }
            if (!$Task->save()) {
                throw new \Exception(_('Failed to save the task'));
            }
            // A multicast join is found by its session through this row:
            // TaskQueue::checkIn() throws "Invalid Multicast Session" for a
            // multicast task without one. A registered host gets the same
            // row from Host::createImagePackage(). Its save() also writes the
            // task's lasting session link (#2259).
            if ($mc && $mc->isValid()) {
                $saved = (new MulticastSessionAssociation())
                    ->set('msID', $mc->get('id'))
                    ->set('taskID', $Task->get('id'))
                    ->save();
                if (!$saved) {
                    // A task that can never check in must not stay behind
                    // for the reaper to find a day later.
                    $Task->destroy();
                    throw new \Exception(_('Unable to create association'));
                }
            }
            // The Queued row that recordState() writes for every new task.
            TaskLog::recordState($Task);
            // The first IP that boots a task owns its FOS secrets (#2607).
            // This boot is a new boot of the task. arm() never throws, and
            // an empty $bootIp arms nothing, so this cannot block imaging.
            TaskBootArm::arm(
                (int)$Task->get('id'),
                (string)$bootIp,
                true,
                $mac
            );
            return $raw;
        } catch (\Exception $e) {
            // A FOS deploy must never be blocked by this: its caller boots
            // the machine without a token, as it did before this existed. A
            // multicast join, a deploy by hardware model and a WIM deploy
            // need the token, so their callers refuse.
            self::logFault(
                sprintf(
                    '%s: %s: %s',
                    _('Failed to issue a boot token'),
                    _('Error'),
                    $e->getMessage()
                )
            );
            return null;
        }
    }

    /**
     * Queue an already authorized hostless archive deploy on the main server.
     * One transaction acquires the archive lock, saves the task and binds its
     * source. The token can find the task while it is Preparing. The normal
     * archive handoff still needs Ready before FOS can start.
     */
    public static function issueArchive(
        Image $image,
        StorageNode $node,
        int $generation,
        string $mac,
        string $createdBy,
        string $clientArch,
        bool $shutdown,
        bool $debug,
        bool $askDisk
    ): string {
        $mac = strtolower(trim($mac));
        if (NodeWrites::active() || false === filter_var($mac, FILTER_VALIDATE_MAC)) {
            throw new DeployRefused(_('Archived deployment could not identify this boot client'));
        }
        if (!$image->isValid() || !$image->get('isEnabled') || $generation < 0
            || !$node->isValid() || 1 !== (int)$node->get('isEnabled') || (int)$node->get('maxClients') < 1
        ) {
            throw new DeployRefused(_('Archived deployment source is unavailable'));
        }
        $type = new TaskType(TaskType::DEPLOY);
        $raw = bin2hex(random_bytes(32));
        $task = self::_hostlessTask($type, $image, $node, $mac, $createdBy, $raw)
            ->set('archiveGeneration', $generation)
            ->set('shutdown', (int)$shutdown)
            ->set('isDebug', (int)$debug)
            ->set('diskselect', $askDisk ? 2 : 0);
        $imageID = (int)$image->get('id');
        $nodeID = (int)$node->get('id');
        $archives = new ImageArchiveManager();
        self::$DB->transaction(static function () use (
            $archives,
            $image,
            $imageID,
            $generation,
            $nodeID,
            $clientArch,
            $task
        ): void {
            $archive = $archives->lockDeploymentArchive($imageID, $generation, $nodeID);
            if (!(new ImageManifestFileManager())->hasGeneration($imageID, $generation)) {
                throw new DeployRefused(_('The archived generation has no capture manifest'));
            }
            $legacy = ImageArchiveManager::captureSettings($image);
            $settings = ImageArchiveManager::partcloneSettings($archive['iaCaptureSettings'], $legacy);
            if (null === $settings) {
                throw new DeployRefused(_('The archived generation does not support native unicast deployment'));
            }
            if (!Architecture::canRun(ImageArchiveManager::settingsArchName($image, $settings), $clientArch)) {
                throw new DeployRefused(_('The archived generation is incompatible with this client architecture'));
            }
            if (!$task->save()) {
                throw new \RuntimeException(_('Failed to save the task'));
            }
            $archives->holdForDeployment($imageID, $generation, $nodeID, 'task', (int)$task->get('id'), null, $legacy);
            TaskLog::recordState($task);
        });
        self::_cancelEarlierArchives($mac, (int)$task->get('id'));
        return $raw;
    }

    /**
     * Cancel the archived hostless tasks this machine left behind.
     *
     * The token lives in the running iPXE script only, so a power cycle while
     * the archive is Preparing loses it. The person then selects again, and
     * the earlier task would hold its archive and rebuilt files for a day.
     * Runs after the new task is saved, so a refused selection cancels nothing.
     */
    private static function _cancelEarlierArchives(string $mac, int $taskID): void
    {
        try {
            $states = array_map('intval', (array)TaskState::getQueuedStates());
            $rows = self::$DB->query(
                'SELECT `taskID` FROM `tasks` WHERE `taskHostID` IS NULL'
                . " AND `taskTokenHash` <> '' AND `taskArchiveGeneration` IS NOT NULL"
                . ' AND `taskMAC` = :mac AND `taskID` < :task'
                . ' AND `taskStateID` IN (' . implode(',', $states) . ')',
                [],
                [':mac' => $mac, ':task' => $taskID]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            foreach ((array)$rows as $row) {
                (new Task((int)$row['taskID']))->cancel();
            }
        } catch (\Exception $error) {
            // The new task is good. The reaper ends the old one within a day.
            self::logFault($error->getMessage());
        }
    }

    /**
     * Settings shared by every hostless task created at the boot menu.
     */
    private static function _hostlessTask($type, $image, $node, string $mac, string $createdBy, string $raw): Task
    {
        return (new Task())
            ->set('name', sprintf('Unregistered - %s', $mac))
            // taskCreateBy is varchar(200).
            ->set('createdBy', mb_substr($createdBy, 0, 200))
            ->set('isForced', 0)
            ->set('stateID', TaskState::getQueuedState())
            ->set('typeID', (int)$type->get('id'))
            ->set('imageID', (int)$image->get('id'))
            ->set('storagegroupID', (int)$node->get('storagegroupID'))
            ->set('storagenodeID', (int)$node->get('id'))
            ->set('NFSLastMemberID', (int)$node->get('id'))
            ->set('mac', $mac)
            ->set('tokenHash', hash('sha256', $raw))
            // TaskLog can use the objects the caller already loaded.
            ->set('type', $type)
            ->set('image', $image)
            ->set('storagenode', $node);
    }
    /**
     * Finds the active hostless task a token belongs to.
     *
     * The token alone is not enough: the request must also come from the
     * MAC the task was issued for. Anything else returns an empty Task.
     *
     * @param array  $macs the MACs the request names.
     * @param string $raw  the raw token FOS sent.
     *
     * @return Task a valid Task, or an empty (invalid) one.
     */
    public static function taskFor(array $macs, $raw)
    {
        $states = array_map(
            'intval',
            array_merge(
                (array)TaskState::getQueuedStates(),
                [TaskState::getProgressState()]
            )
        );
        $taskID = self::_findTaskID(
            $macs,
            $raw,
            '`taskStateID` IN (' . implode(',', $states) . ')',
            []
        );
        if ($taskID < 1) {
            return new Task();
        }
        $Task = new Task($taskID);
        return $Task->isValid() ? $Task : new Task();
    }

    /**
     * Resolve a temporary host's firmware task for its exact boot MAC.
     * Cache and report callers accept only an already checked-in task.
     * $ended finds a task in that ended state, to answer a repeated checkout.
     */
    public static function taskForMaintenance(
        Host $host,
        string $mac,
        string $raw,
        bool $checkedIn = false,
        ?int $ended = null
    ): ?Task {
        if (!$host->isValid() || $host->get('pending') || !$host->isMaintenanceOnly()
            || !MaintenanceInventory::inServingSite($host)
        ) {
            return null;
        }
        $progress = (int)TaskState::getProgressState();
        $states = $checkedIn ? [$progress] : array_merge(
            array_map('intval', (array)TaskState::getQueuedStates()),
            [$progress]
        );
        if ($ended !== null) {
            $states = [$ended];
        }
        $id = self::_findTaskID(
            [$mac],
            $raw,
            '`taskStateID` IN (' . implode(',', $states) . ')',
            [],
            (int)$host->get('id')
        );
        $task = $id > 0 ? new Task($id) : null;
        $mode = $task ? MaintenanceInventory::mode($task) : '';
        if (!$task || !MaintenanceInventory::enabled($mode)
            || ($mode === MaintenanceInventory::UPDATE && self::$httpproto !== 'https')
        ) {
            return null;
        }
        if ($mode === MaintenanceInventory::UPDATE && MaintenanceInventory::hasRecoverySchema()) {
            $row = self::$DB->query(
                'SELECT taskMaintenanceDeadline FROM tasks WHERE taskID = :task',
                [],
                [':task' => $id]
            )->fetch(\PDO::FETCH_ASSOC)->get();
            if (!$row || ($row['taskMaintenanceDeadline'] !== null
                && $row['taskMaintenanceDeadline'] <= self::niceDate()->format('Y-m-d H:i:s'))
            ) {
                return null;
            }
        }
        if ($ended !== null) {
            $checked = (string)$task->get('checkInTime');
            if (!self::validDate($checked) || self::niceDate($checked) < self::niceDate(self::NO_REPORT_AGE)) {
                return null;
            }
        }
        return $task;
    }

    /**
     * Resolve only an update's readback authority. Ended attempts can still
     * report before their recovery deadline, even with new updates switched off.
     */
    public static function maintenanceReadback(Host $host, string $mac, string $raw): ?Task
    {
        if (self::$httpproto !== 'https' || !MaintenanceInventory::hasRecoverySchema()
            || !$host->isValid() || $host->get('pending') || !$host->isMaintenanceOnly()
            || !MaintenanceInventory::inServingSite($host)
        ) {
            return null;
        }
        $id = self::_findTaskID(
            [$mac],
            $raw,
            '((taskMaintenanceResult IS NULL AND (taskMaintenanceDeadline > :now OR taskMaintenanceDeadline IS NULL)) '
            . 'OR (taskMaintenanceResult IS NOT NULL AND taskStateChangedTime > :recent))',
            [
                ':now' => self::niceDate()->format('Y-m-d H:i:s'),
                ':recent' => self::niceDate(self::NO_REPORT_AGE)->format('Y-m-d H:i:s'),
            ],
            (int)$host->get('id'),
            true
        );
        return $id > 0 ? new Task($id) : null;
    }
    /**
     * Finds the newest task for a token, a MAC and a state clause: a hostless
     * task, or with $hostID the firmware task of that temporary
     * host.
     *
     * The one place that normalizes the MACs, binds the values and builds the
     * SELECT, so taskFor(), taskForMaintenance(), maintenanceReadback() and
     * completedTask() cannot drift.
     *
     * @param array  $macs        the MACs the request names.
     * @param string $raw         the raw token FOS sent.
     * @param string $stateClause SQL for the state test, no user data in it.
     * @param array  $stateParams values bound for the state clause.
     * @param int    $hostID      Exact temporary host ID, or zero for hostless.
     * @param bool   $readback    Only the update or verification task of that host.
     *
     * @return int the task id, 0 when nothing matches or the query failed.
     */
    private static function _findTaskID(
        array $macs,
        $raw,
        $stateClause,
        array $stateParams,
        int $hostID = 0,
        bool $readback = false
    ) {
        $raw = strtolower(trim((string)$raw));
        $lowered = [];
        foreach ($macs as $mac) {
            $mac = strtolower(trim((string)$mac));
            if ('' !== $mac) {
                $lowered[$mac] = $mac;
            }
        }
        if (!self::isToken($raw) || count($lowered) < 1) {
            return 0;
        }
        $params = array_merge(
            [':hash' => hash('sha256', $raw)],
            $stateParams
        );
        $holders = [];
        foreach (array_values($lowered) as $i => $mac) {
            $holders[] = ':mac' . $i;
            $params[':mac' . $i] = $mac;
        }
        $hostClause = '`taskHostID` IS NULL';
        if ($readback) {
            $hostClause = "`taskHostID` = :host AND `taskTypeID` = :update AND `taskMaintenanceMode` IN ('update', 'verify')";
            $params[':host'] = $hostID;
            $params[':update'] = TaskType::FIRMWARE_UPDATE;
        } elseif ($hostID > 0) {
            $hostClause = '`taskHostID` = :host AND ((`taskTypeID` = :inventory '
                . "AND `taskMaintenanceMode` IN ('inventory', 'availability')) "
                . "OR (`taskTypeID` = :update AND `taskMaintenanceMode` = 'update'))";
            $params[':host'] = $hostID;
            $params[':inventory'] = TaskType::FIRMWARE_INVENTORY;
            $params[':update'] = TaskType::FIRMWARE_UPDATE;
        }
        $rows = self::$DB->query(
            'SELECT `taskID` FROM `tasks` '
            . 'WHERE `taskTokenHash` = :hash '
            . 'AND ' . $hostClause . ' '
            . 'AND ' . $stateClause . ' '
            . 'AND `taskMAC` IN (' . implode(',', $holders) . ') '
            . 'ORDER BY `taskID` DESC LIMIT 1',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return 0;
        }
        return (int)($rows[0]['taskID'] ?? 0);
    }
    /**
     * Tells whether a posted value has the form of a boot token.
     *
     * Only two kinds of task have one: a hostless deploy, for an unregistered
     * or a pending host, and the firmware task of a temporary host. So a
     * request with a token is never about the task of a registered host,
     * whatever the token finds (#3898).
     *
     * @param string $raw the value FOS sent.
     *
     * @return bool
     */
    public static function isToken($raw)
    {
        return 1 === preg_match('/^[0-9a-f]{64}$/i', trim((string)$raw));
    }
    /**
     * Resolves the posted token to its hostless task, if there is one.
     *
     * Token first, then host, on every FOS endpoint: when a token was posted
     * and it finds an active task for the MAC that came with it, the normal
     * host lookup is skipped and self::$Host is an EMPTY Host, so no write
     * further down can land on a registered host by accident. When no token
     * was posted, or the value is not a token, this returns null and leaves
     * the request for the normal host flow, untouched. The firmware task of a
     * temporary host comes next, and that host stays in self::$Host.
     *
     * A token that finds no active task throws: its deploy has ended (#3877),
     * or its task was deleted and nothing is left to tell that (#3898). The
     * machine can be registered by now, with a task of its own, and a late
     * report of the old deploy must not act on that one. A lookup that fails
     * throws too, so no answer never means the host flow.
     *
     * @throws \Exception
     *
     * @return Task|null the token's task, or null to use the host flow.
     */
    public static function resolve()
    {
        $raw = self::posted();
        if (!self::isToken($raw)) {
            return null;
        }
        // Parses the MACs into self::$postedMacs and does not throw for an
        // unregistered machine. The host it may find is discarded below.
        self::getHostItem(false, false, true);
        // What the machine sent, not requestMacs: the pending filter or an
        // ignore flag can drop the address of the task (#3599). The token and
        // the address of the task must still match.
        $Task = self::taskFor(self::$postedMacs, $raw);
        if (!$Task->isValid()) {
            // A temporary host reports its firmware task with a token too, and
            // keeps its host.
            $firmware = self::$Host->isMaintenanceOnly()
                ? self::taskForMaintenance(self::$Host, (string)(self::$requestMacs[0] ?? ''), $raw)
                : null;
            if (null !== $firmware) {
                return $firmware;
            }
        }
        self::$Host = new Host();
        if (!$Task->isValid()) {
            throw TaskingElement::noActiveTask(
                '',
                implode('|', self::$postedMacs)
            );
        }
        return $Task;
    }
    /**
     * Finds the token's hostless deploy that already completed.
     *
     * The token variant of TaskQueue::ackIfAlreadyComplete(): a retry whose
     * first checkout succeeded, but whose reply FOS lost, finds no active
     * task. The newest Complete hostless task with this token and MAC,
     * checked in within the last day, means the completion already happened.
     * The same one-day bound stops an old task being mistaken for this one.
     * The task is returned so the ack can send its X-FOG-Shutdown header
     * (#2286).
     *
     * @param array  $macs the MACs the request names.
     * @param string $raw  the raw token FOS sent.
     * @param string $id   the task ID FOS sent, if any. The task that it names
     *                     cannot be mistaken, so it has no one-day bound.
     *
     * @return Task|null the completed task, null when there is none.
     */
    public static function completedTask(array $macs, $raw, $id = '')
    {
        $taskID = self::_findTaskID(
            $macs,
            $raw,
            '`taskStateID` = :state',
            [':state' => (int)self::getCompleteState()]
        );
        if ($taskID < 1) {
            return null;
        }
        $Task = new Task($taskID);
        // Only a deploy is issued a token, and only a deploy is acked here,
        // as the host variant does for type=down.
        if (!$Task->isValid()
            || !in_array((int)$Task->get('typeID'), TaskType::deployIDs(), true)
        ) {
            return null;
        }
        if ($id === (string)$taskID) {
            return $Task;
        }
        $checkin = trim((string)$Task->get('checkInTime'));
        if (!self::validDate($checkin)) {
            return null;
        }
        try {
            $elapsed = self::niceDate()->getTimestamp()
                - self::niceDate($checkin)->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
        return $elapsed >= 0 && $elapsed <= 86400 ? $Task : null;
    }
    /**
     * Names the machine of a task for an audit row or a notification.
     *
     * A hostless task has no host name, so it is named by the MAC it was
     * issued for. A registered host keeps its name, unchanged.
     *
     * @param Task $Task the task being worked on.
     * @param Host $Host the request host (empty when the token won).
     *
     * @return string
     */
    public static function label($Task, $Host)
    {
        if ($Task->isHostless()) {
            return self::hostlessLabel($Task->get('mac'));
        }
        return (string)$Host->get('name');
    }
    /**
     * Names the machine of a hostless task, by the MAC it was issued for.
     *
     * @param string $mac the MAC of the task.
     *
     * @return string
     */
    public static function hostlessLabel($mac)
    {
        // Untranslated on purpose: it is stored in audit rows and sent in
        // notifications, so a stored row must not depend on the viewer's
        // language. The UI label is translated in
        // TaskManagement::_unregisteredLabel().
        return sprintf('%s (unregistered)', $mac);
    }
    /**
     * Returns the token FOS posted, or an empty string.
     *
     * @return string
     */
    public static function posted()
    {
        $value = filter_input(INPUT_POST, self::FIELD);
        if (null === $value || false === $value || '' === trim($value)) {
            $value = filter_input(INPUT_GET, self::FIELD);
        }
        return (null === $value || false === $value) ? '' : trim($value);
    }
}
