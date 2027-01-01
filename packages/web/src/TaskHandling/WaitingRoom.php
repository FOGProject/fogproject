<?php
/**
 * Site-local Waiting Rooms and the handoff to native deployment.
 *
 * PHP version 7.4+
 */
namespace FOG\TaskHandling;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Base\SmbiosIdentity;
use FOG\Boot\Registration;
use FOG\Boot\UbootTftpSync;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Items\Site;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\HostManager;
use FOG\Net\ReportToken;
use FOG\Service\NodeWrites;

final class WaitingRoom extends FOGBase
{
    const MENU = 'fog.waitingroom';
    const DEFAULT_INTERVAL = 15;
    const MAX_INTERVAL = 60;
    const DEFAULT_MINUTES = 120;
    const MAX_MINUTES = 1440;
    const MAX_ROOM_SESSIONS = 1000;
    const MAX_JOINS_PER_ADDRESS = 120;
    const MAX_JOINS_PER_ROOM = 300;
    const JOIN_WINDOW = 60;

    public static function enabled(): bool
    {
        return '1' === (string)self::getSetting('FOG_WAITING_ROOM_ENABLED');
    }

    private static function interval(): int
    {
        return max(self::DEFAULT_INTERVAL, min(self::MAX_INTERVAL, (int)self::getSetting('FOG_WAITING_ROOM_INTERVAL')));
    }

    public static function canDeploy(int $userID): bool
    {
        return Authorization::can('host.task', $userID)
            && Authorization::canTaskType(TaskType::DEPLOY, $userID);
    }

    public static function siteAllowed(int $site, int $userID): bool
    {
        if (!SiteScope::sitesInUse()) {
            return $site === 0;
        }
        $object = new Site($site);
        return $site > 0 && $object->isValid() && !$object->isCatchAll()
            && (SiteScope::isUnscoped($userID) || in_array($site, SiteScope::userSiteIDs($userID), true)
                || Authorization::isUnrestricted($userID));
    }

    private static function hostSites(int $hostID): array
    {
        if (!SiteScope::sitesInUse()) {
            return [0];
        }
        return SiteScope::sitesOfHosts([$hostID])[$hostID] ?? [];
    }

    private static function rows(string $sql, array $params = []): array
    {
        $result = self::$DB->query($sql, [], $params);
        if (false !== $result->error) {
            throw new \RuntimeException(_('Could not read the Waiting Room.'), 503);
        }
        return (array)$result->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
    }

    public static function open(int $site, int $minutes, bool $signIn, int $userID): int
    {
        if (NodeWrites::active() || !self::enabled() || !self::canDeploy($userID) || !self::siteAllowed($site, $userID)
            || (!$signIn && !Authorization::isUnrestricted($userID))
        ) {
            throw new \RuntimeException(_('You cannot open this Waiting Room.'), 403);
        }
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new \InvalidArgumentException(_('Choose an opening duration between 1 and 1440 minutes.'));
        }
        self::prune();
        return self::$DB->transaction(static function () use ($site, $minutes, $signIn, $userID): int {
            $end = time() + $minutes * 60;
            self::$DB->query(
                'INSERT IGNORE INTO waitingRooms (siteID, activeSite, createdBy, endsAt, signIn) '
                . 'VALUES (:site,:active,:user,:end,:signin)',
                [],
                [':site' => $site, ':active' => $site, ':user' => $userID, ':end' => $end, ':signin' => (int)$signIn]
            );
            if (self::$DB->affectedRows() !== 1) {
                throw new \RuntimeException(_('A Waiting Room is already open for this site.'), 409);
            }
            $id = self::$DB->insertId();
            $audit = Audit::record([
                'type' => 'waitingroom.open',
                'subjectType' => 'waitingroom',
                'subjectID' => $id,
                'permission' => 'host.task',
                'outcome' => Audit::ALLOWED,
                'text' => sprintf('User %d opened Waiting Room %d for site %d until %s UTC. Sign-in %s.',
                    $userID, $id, $site, gmdate('Y-m-d H:i:s', $end), $signIn ? 'required' : 'off'),
                'affectedCount' => 1,
                'renderable' => 1,
            ]);
            if ($audit === false) {
                throw new \RuntimeException(_('Could not record the Waiting Room in the audit log.'), 500);
            }
            return $id;
        });
    }

    public static function close(int $room, int $userID): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Waiting Rooms are managed by the main server.'), 403);
        }
        $row = self::room($room);
        if (!$row || !self::canDeploy($userID) || !self::siteAllowed((int)$row['siteID'], $userID)) {
            throw new \RuntimeException(_('You cannot close this Waiting Room.'), 403);
        }
        $result = self::$DB->query('UPDATE waitingRooms SET activeSite=NULL,closedAt=:now WHERE id=:room AND activeSite IS NOT NULL',
            [], [':now' => time(), ':room' => $room]);
        if (false !== $result->error) {
            throw new \RuntimeException(_('Could not close the Waiting Room.'), 503);
        }
    }

    /** Retain closed sessions briefly so a last poll can see the room end. */
    public static function prune(): void
    {
        if (NodeWrites::active()) {
            return;
        }
        $now = time();
        self::$DB->query(
            'UPDATE waitingRooms SET activeSite=NULL,closedAt=endsAt WHERE activeSite IS NOT NULL AND endsAt<=:now',
            [], [':now' => $now]
        );
        self::$DB->query(
            'DELETE FROM waitingRooms WHERE activeSite IS NULL AND closedAt<:before',
            [], [':before' => $now - 600]
        );
    }

    public static function room(int $id): ?array
    {
        return self::rows('SELECT * FROM waitingRooms WHERE id=:id', [':id' => $id])[0] ?? null;
    }

    public static function rooms(): array
    {
        self::prune();
        return self::rows('SELECT * FROM waitingRooms WHERE activeSite IS NOT NULL ORDER BY siteID');
    }

    public static function roomForHost(Host $host): ?array
    {
        if (NodeWrites::active() || !$host->isValid() || $host->get('pending') || $host->isMaintenanceOnly()) {
            return null;
        }
        $sites = self::hostSites((int)$host->get('id'));
        if (!$sites) {
            return null;
        }
        $rooms = self::rows('SELECT * FROM waitingRooms WHERE activeSite IN ('
            . implode(',', array_map('intval', $sites)) . ') AND endsAt>:now LIMIT 2', [':now' => time()]);
        return count($rooms) === 1 ? $rooms[0] : null;
    }

    public static function identity(array $reported): array
    {
        $identity = SmbiosIdentity::usable(array_intersect_key($reported, ['sysuuid' => true, 'sysserial' => true]));
        if (isset($identity['sysuuid']) && !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $identity['sysuuid'])) {
            unset($identity['sysuuid']);
        }
        if (isset($identity['sysserial']) && !preg_match('/^[\x20-\x7e]{1,250}$/D', $identity['sysserial'])) {
            unset($identity['sysserial']);
        }
        return $identity;
    }

    public static function fosHardware(): array
    {
        $uuid = filter_input(INPUT_POST, 'waiting_uuid');
        $serial = filter_input(INPUT_POST, 'waiting_serial');
        if ($uuid === null && $serial === null) {
            return Registration::smbiosFromRequest();
        }
        return ['sysuuid' => (string)$uuid, 'sysserial' => (string)$serial];
    }

    /** At least one overlap, with no contradictory usable inventory value. */
    public static function inventoryMatches(array $known, array $reported): bool
    {
        $matches = false;
        foreach (array_intersect_key($known, $reported) as $field => $value) {
            if (!SmbiosIdentity::same($value, $reported[$field])) {
                return false;
            }
            $matches = true;
        }
        return $matches;
    }

    private static function rate(int $room, string $address): bool
    {
        $minute = intdiv(time(), self::JOIN_WINDOW);
        self::$DB->query('DELETE FROM waitingRoomJoinRate WHERE roomID=:room AND bucket<:bucket',
            [], [':room' => $room, ':bucket' => $minute]);
        $allowed = true;
        foreach (['' => self::MAX_JOINS_PER_ROOM, $address => self::MAX_JOINS_PER_ADDRESS] as $source => $maximum) {
            $params = [':room' => $room, ':bucket' => $minute, ':source' => $source];
            self::$DB->query('INSERT INTO waitingRoomJoinRate (roomID,bucket,sourceAddress,attempts) '
                . 'VALUES (:room,:bucket,:source,1) ON DUPLICATE KEY UPDATE attempts=LEAST(attempts+1, 100000)',
                [], $params);
            $count = self::rows('SELECT attempts FROM waitingRoomJoinRate '
                . 'WHERE roomID=:room AND bucket=:bucket AND sourceAddress=:source', $params);
            $allowed = $allowed && (int)($count[0]['attempts'] ?? PHP_INT_MAX) <= $maximum;
        }
        return $allowed;
    }

    public static function join(Host $host, array $reported, string $mac, string $address, ?int $userID): array
    {
        $identity = self::identity($reported);
        $hostID = (int)$host->get('id');
        $room = self::roomForHost($host);
        if (!$room || !self::enabled() || !filter_var($address, FILTER_VALIDATE_IP)
            || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D', $mac)) {
            throw new \RuntimeException(_('No Waiting Room is open for this computer.'));
        }
        if ((int)$room['signIn'] && ($userID === null || !self::canDeploy($userID)
            || !self::siteAllowed((int)$room['siteID'], $userID)
            || !Authorization::objectInScope('host', $hostID, $userID))
        ) {
            throw new \RuntimeException(_('This account cannot add the computer to the Waiting Room.'), 403);
        }
        $result = self::$DB->transaction(static function () use ($room, $host, $hostID, $identity, $mac, $address): array {
            $current = self::lockRoom((int)$room['id']);
            if (!in_array((int)$current['siteID'], self::hostSites($hostID), true)
                || !self::rate((int)$room['id'], $address)) {
                return ['error' => _('The Waiting Room cannot admit this computer now.')];
            }
            if (!(int)$current['signIn']) {
                $inventory = $host->get('inventory');
                $known = self::identity(['sysuuid' => $inventory->get('sysuuid'), 'sysserial' => $inventory->get('sysserial')]);
                if (!$inventory->isValid() || !self::inventoryMatches($known, $identity)
                    || (int)HostManager::resolveHostBySmbios($identity) !== $hostID) {
                    return ['error' => _('Hardware identification failed. Use the native FOG registration menu.')];
                }
            }
            Host::lockRows([$hostID]);
            $params = [':room' => (int)$room['id'], ':host' => $hostID];
            $claim = self::rows('SELECT s.roomID FROM waitingRoomSessions s INNER JOIN waitingRooms r ON r.id=s.roomID '
                . 'WHERE s.hostID=:host AND r.activeSite IS NOT NULL AND r.endsAt>:now LIMIT 1',
                [':host' => $hostID, ':now' => time()]);
            if ($claim) {
                self::$DB->query('UPDATE waitingRoomSessions SET conflicted=1 WHERE roomID=:room AND hostID=:host',
                    [], [':room' => (int)$claim[0]['roomID'], ':host' => $hostID]);
                return ['error' => _('Another computer has already claimed this host in the Waiting Room.')];
            }
            $count = self::rows('SELECT COUNT(*) AS total FROM waitingRoomSessions WHERE roomID=:room', [':room' => (int)$room['id']]);
            if ((int)$count[0]['total'] >= self::MAX_ROOM_SESSIONS) {
                return ['error' => _('The Waiting Room has reached its admission limit.')];
            }
            $token = bin2hex(random_bytes(32));
            $now = time();
            $end = (int)$current['endsAt'];
            if ($end <= $now) {
                return ['error' => _('The Waiting Room has closed.')];
            }
            self::$DB->query('INSERT INTO waitingRoomSessions '
                . '(roomID,hostID,bootMac,uuid,serialNumber,tokenHash,joinedAt,lastSeen,staleAt) '
                . 'VALUES (:room,:host,:mac,:uuid,:serial,:hash,:joined,:seen,:stale)', [], $params + [
                    ':mac' => $mac, ':uuid' => $identity['sysuuid'] ?? '', ':serial' => $identity['sysserial'] ?? '',
                    ':hash' => hash('sha256', $token), ':joined' => $now, ':seen' => $now,
                    ':stale' => $now + 3 * self::interval(),
                ]);
            return ['token' => $token, 'remaining' => $end - $now];
        });
        if (isset($result['error'])) {
            throw new \RuntimeException($result['error'], 409);
        }
        return $result;
    }

    private static function lockRoom(int $room): array
    {
        $current = self::rows('SELECT * FROM waitingRooms WHERE id=:room FOR UPDATE', [':room' => $room])[0] ?? null;
        if (!$current || $current['activeSite'] === null || (int)$current['endsAt'] <= time()) {
            throw new \RuntimeException(_('The Waiting Room has closed.'), 409);
        }
        return $current;
    }

    /** The caller can only refresh its own session. An old sequence never renews it. */
    public static function poll(string $token, string $mac, int $sequence): string
    {
        if (NodeWrites::active() || $sequence < 1 || !preg_match('/^[0-9a-f]{64}$/D', $token)
            || !preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D', $mac)) {
            return 'invalid';
        }
        $params = [':hash' => hash('sha256', $token), ':mac' => $mac];
        $session = self::rows('SELECT s.roomID,s.sequence,s.taskID,r.activeSite,r.endsAt '
            . 'FROM waitingRoomSessions s INNER JOIN waitingRooms r ON r.id=s.roomID '
            . 'WHERE s.tokenHash=:hash AND s.bootMac=:mac', $params)[0] ?? null;
        if (!$session || $sequence <= (int)$session['sequence']) {
            return 'invalid';
        }
        $now = time();
        if (!self::enabled() || $session['activeSite'] === null || (int)$session['endsAt'] <= $now) {
            return 'closed';
        }
        $interval = self::interval();
        self::$DB->query('UPDATE waitingRoomSessions s INNER JOIN waitingRooms r ON r.id=s.roomID '
            . 'SET s.sequence=:sequence,s.lastSeen=:seen,s.staleAt=:stale '
            . 'WHERE s.tokenHash=:hash AND s.bootMac=:mac AND s.sequence<:newSequence '
            . 'AND r.activeSite IS NOT NULL AND r.endsAt>:now', [], $params + [
                ':sequence' => $sequence, ':newSequence' => $sequence, ':seen' => $now,
                ':now' => $now, ':stale' => $now + 3 * $interval,
            ]);
        if (self::$DB->affectedRows() !== 1) {
            return 'invalid';
        }
        if ((int)$session['taskID'] > 0) {
            $task = new Task((int)$session['taskID']);
            return $task->isValid() && in_array((int)$task->get('stateID'), self::getQueuedStates(), true)
                ? 'reboot' : 'closed';
        }
        return sprintf('wait %d %d', $interval, (int)$session['endsAt'] - $now);
    }

    public static function sessions(int $room): array
    {
        return self::rows('SELECT s.hostID,s.bootMac,s.uuid,s.serialNumber,s.joinedAt,s.lastSeen,'
            . 's.staleAt,s.sequence,s.conflicted,s.taskID,h.hostName,i.iSysproduct AS model FROM waitingRoomSessions s '
            . 'INNER JOIN hosts h ON h.hostID=s.hostID '
            . 'LEFT JOIN inventory i ON i.iHostID=s.hostID WHERE s.roomID=:room ORDER BY h.hostName',
            [':room' => $room]);
    }

    public static function selectable(array $session, int $now): bool
    {
        return (int)$session['staleAt'] > $now && (int)$session['sequence'] > 0
            && !(int)$session['conflicted'] && !(int)$session['taskID']
            && ($session['uuid'] !== '' || $session['serialNumber'] !== '');
    }

    public static function allowsType(int $type): bool
    {
        return in_array($type, [TaskType::DEPLOY, TaskType::MULTICAST], true);
    }

    /** @phpstan-impure */
    private static function activeTasks(array $hosts): array
    {
        $states = array_map('intval', array_merge(self::getQueuedStates(), [(int)self::getProgressState()]));
        return self::rows('SELECT taskID,taskHostID,taskTypeID FROM tasks '
            . 'WHERE taskHostID IN (' . implode(',', $hosts) . ') AND taskStateID IN (' . implode(',', $states) . ') '
            . 'FOR UPDATE');
    }

    /** Attach a snapshot to each exact task, in the same commit as the queue. */
    public static function assign(int $room, array $hosts, int $type, int $userID, callable $queue): void
    {
        $hosts = array_values(array_unique(array_filter(array_map('intval', $hosts))));
        if (NodeWrites::active() || !self::enabled() || !self::allowsType($type) || !$hosts
            || !Authorization::can('host.task', $userID) || !Authorization::canTaskType($type, $userID)) {
            throw new \RuntimeException(_('Invalid Waiting Room deployment selection.'));
        }
        $assign = static function () use ($room, $hosts, $type, $userID, $queue): void {
            self::$DB->transaction(static function () use ($room, $hosts, $type, $userID, $queue): void {
                self::assignInTransaction($room, $hosts, $type, $userID, $queue);
            });
        };
        if ($type === TaskType::MULTICAST) {
            // Hold the native port allocation lock until the batch commits.
            MulticastSession::withPortLock($assign);
        } else {
            UbootTftpSync::hold();
            try {
                $assign();
            } finally {
                UbootTftpSync::release();
            }
        }
    }

    private static function assignInTransaction(int $room, array $hosts, int $type, int $userID, callable $queue): void
    {
        $current = self::lockRoom($room);
        if (!self::siteAllowed((int)$current['siteID'], $userID)) {
            throw new \RuntimeException(_('This Waiting Room is outside your sites.'), 403);
        }
        Host::lockRows($hosts);
        $rows = self::rows('SELECT * FROM waitingRoomSessions WHERE roomID=:room '
            . 'AND hostID IN (' . implode(',', $hosts) . ') FOR UPDATE', [':room' => $room]);
        $sessions = array_column($rows, null, 'hostID');
        foreach ($hosts as $hostID) {
            if (!isset($sessions[$hostID]) || !self::selectable($sessions[$hostID], time())
                || !in_array((int)$current['siteID'], self::hostSites($hostID), true)
                || !Authorization::objectInScope('host', $hostID, $userID)) {
                throw new \RuntimeException(_('A selected computer is no longer available in this Waiting Room.'), 409);
            }
        }
        if (self::activeTasks($hosts)) {
            throw new \RuntimeException(_('A selected host already has an active task.'), 409);
        }
        $queue();
        $tasks = self::activeTasks($hosts);
        if (!$tasks || count($tasks) !== count($hosts) || count(array_unique(array_column($tasks, 'taskHostID'))) !== count($hosts)) {
            throw new \RuntimeException(_('The selected hosts could not all be tasked.'), 409);
        }
        foreach ($tasks as $task) {
            $hostID = (int)$task['taskHostID'];
            if ((int)$task['taskTypeID'] !== $type || (int)$current['endsAt'] <= time()) {
                throw new \RuntimeException(_('The Waiting Room deployment could not be committed.'), 409);
            }
            $session = $sessions[$hostID];
            $taskID = (int)$task['taskID'];
            self::$DB->query('UPDATE tasks SET taskWaitingUuid=:uuid,taskWaitingSerial=:serial WHERE taskID=:task',
                [], [':uuid' => $session['uuid'], ':serial' => $session['serialNumber'], ':task' => $taskID]);
            self::$DB->query('UPDATE waitingRoomSessions SET taskID=:task WHERE roomID=:room AND hostID=:host',
                [], [':task' => $taskID, ':room' => $room, ':host' => $hostID]);
        }
    }

    public static function taskRefusal($task, ?array $reported = null): string
    {
        $expected = $task instanceof Task ? $task->waitingHardware() : [];
        if (!$expected) {
            return '';
        }
        $actual = self::identity($reported ?? self::fosHardware());
        foreach ($expected as $field => $value) {
            if (!isset($actual[$field]) || !SmbiosIdentity::same($value, $actual[$field])) {
                self::logFaultOnce(sprintf('Waiting Room task %d refused: %s %s.',
                    (int)$task->get('id'), $field, isset($actual[$field]) ? 'differs' : 'missing'));
                return _('The hardware of this computer does not match the Waiting Room task.');
            }
        }
        return '';
    }

    public static function reportRefusal(Task $task, string $token): string
    {
        if (!$task->waitingHardware()) {
            return '';
        }
        return ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token);
    }
}
