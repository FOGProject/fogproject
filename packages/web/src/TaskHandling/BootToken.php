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
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\MulticastSessionAssociation;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\TaskBootArm;
use FOG\Service\NodeWrites;

/**
 * Issues and finds the single-use boot token of a hostless task.
 *
 * A deploy or multicast join from the iPXE menu, by a host that is
 * unregistered or pending, is a real Task with no host (taskHostID NULL). It
 * carries the MAC the machine booted with and the menu user. FOS has no host
 * row to be found by, so the boot menu hands it a token on the kernel command
 * line (`fogtoken=<raw>`) and FOS sends it back on every report (forum 18086).
 *
 * The raw token is bin2hex(random_bytes(32)). Only sha256 of it is stored
 * (tasks.taskTokenHash, indexed), so a database read does not give a usable
 * token. The token is single-use in scope, not in count: it finds exactly one
 * active hostless task, and only from a request that also names that task's
 * MAC. When the task leaves the active states the token finds nothing, and a
 * report that still carries it is refused: see resolve() (#3877).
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
     * The name of the kernel argument and of the POST/GET field.
     *
     * @var string
     */
    const FIELD = 'fogtoken';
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
        $bootIp = ''
    ) {
        try {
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
                    'who' => substr((string)$createdBy, 0, 200),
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
            $raw = bin2hex(random_bytes(32));
            $Task = (new Task())
                ->set('name', sprintf('Unregistered - %s', $mac))
                // taskCreateBy is varchar(200).
                ->set('createdBy', substr((string)$createdBy, 0, 200))
                ->set('isForced', 0)
                ->set('stateID', TaskState::getQueuedState())
                ->set('typeID', (int)$TaskType->get('id'))
                ->set('imageID', (int)$Image->get('id'))
                ->set('storagegroupID', (int)$StorageNode->get('storagegroupID'))
                ->set('storagenodeID', (int)$StorageNode->get('id'))
                ->set('NFSLastMemberID', (int)$StorageNode->get('id'))
                ->set('mac', $mac)
                ->set('tokenHash', hash('sha256', $raw))
                // The objects already in hand, so recordState() below does
                // not load the type, image and node again.
                ->set('type', $TaskType)
                ->set('image', $Image)
                ->set('storagenode', $StorageNode);
            // The task flag matches what the kernel line carried for the
            // session. TaskQueue::checkout() sends the flag to FOS, so an
            // unset flag would turn a session's power-off into a reboot
            // (#2286).
            if ($mc && $mc->isValid()) {
                $Task->set('shutdown', $mc->get('shutdown') ? 1 : 0);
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
            // Imaging must never be blocked by this: the caller boots the
            // machine without a token, as it did before this existed.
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
     * Finds the newest hostless task for a token, a MAC and a state clause.
     *
     * The one place that normalizes the MACs, checks the token is 64 hex
     * characters, binds the values and builds the SELECT, so taskFor() and
     * namesTask() and completedTask() cannot drift. Only the state clause
     * differs.
     *
     * @param array  $macs        the MACs the request names.
     * @param string $raw         the raw token FOS sent.
     * @param string $stateClause SQL for the state test, no user data in it.
     * @param array  $stateParams values bound for the state clause.
     *
     * @return int|null the task id, 0 when nothing matches, null when the
     *                  query failed.
     */
    private static function _findTaskID(
        array $macs,
        $raw,
        $stateClause,
        array $stateParams
    ) {
        $raw = strtolower(trim((string)$raw));
        $lowered = [];
        foreach ($macs as $mac) {
            $mac = strtolower(trim((string)$mac));
            if ('' !== $mac) {
                $lowered[$mac] = $mac;
            }
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $raw) || count($lowered) < 1) {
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
        $rows = self::$DB->query(
            'SELECT `taskID` FROM `tasks` '
            . 'WHERE `taskTokenHash` = :hash '
            . 'AND `taskHostID` IS NULL '
            . 'AND ' . $stateClause . ' '
            . 'AND `taskMAC` IN (' . implode(',', $holders) . ') '
            . 'ORDER BY `taskID` DESC LIMIT 1',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        return (int)($rows[0]['taskID'] ?? 0);
    }
    /**
     * Tells whether a token and a MAC name a hostless task, in any state.
     *
     * A caller asks this when taskFor() or completedTask() found nothing, to
     * tell a token whose deploy ended from one that matches no task (#3877).
     * The state is not tested. So a task that ends between the two reads, or
     * an active one whose first read failed, still counts. A failed query
     * counts too: the caller must not go on to the host on no answer.
     *
     * @param array  $macs the MACs the request names.
     * @param string $raw  the raw token FOS sent.
     *
     * @return bool
     */
    public static function namesTask(array $macs, $raw)
    {
        return 0 !== self::_findTaskID($macs, $raw, '1 = 1', []);
    }
    /**
     * Resolves the posted token to its hostless task, if there is one.
     *
     * Token first, then host, on every FOS endpoint: when a token was posted
     * and it finds an active task for the MAC that came with it, the normal
     * host lookup is skipped and self::$Host is an EMPTY Host, so no write
     * further down can land on a registered host by accident. When no token
     * was posted, or it matches no task at all, this returns null and leaves
     * the request for the normal host flow, untouched.
     *
     * A token of a hostless task that has ended throws. The machine can be
     * registered by now, with a task of its own, and a late report of the old
     * deploy must not act on that one (#3877).
     *
     * @throws \Exception
     *
     * @return Task|null the hostless task, or null to use the host flow.
     */
    public static function resolve()
    {
        $raw = self::posted();
        if ('' === $raw) {
            return null;
        }
        try {
            // Parses the MACs into self::$postedMacs and does not throw for
            // an unregistered machine. The host it may find is discarded
            // below when the token wins.
            self::getHostItem(false, false, true);
        } catch (\Exception $e) {
            // Not a way around the token: a host lookup that fails ends the
            // request in Route, and the caller does the same lookup again.
            return null;
        }
        // What the machine sent, not requestMacs: the pending filter or an
        // ignore flag can drop the address of the task (#3599). The token and
        // the address of the task must still match.
        $Task = self::taskFor(self::$postedMacs, $raw);
        if ($Task->isValid()) {
            self::$Host = new Host();
            return $Task;
        }
        if (self::namesTask(self::$postedMacs, $raw)) {
            self::$Host = new Host();
            throw TaskingElement::noActiveTask(
                '',
                implode('|', self::$postedMacs)
            );
        }
        return null;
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
     *
     * @return Task|null the completed task, null when there is none.
     */
    public static function completedTask(array $macs, $raw)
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
