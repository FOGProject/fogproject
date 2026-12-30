<?php
/**
 * Schedules metadata Apply for independent Remote FOG peers.
 *
 * PHP version 7.4+
 *
 * @category Service
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\User;
use FOG\Util\RemoteSecret;

/** Persistent state and one bounded worker for scheduled Remote FOG Apply. */
final class RemoteApplySchedule extends FOGBase
{
    const DEFAULT_MINUTES = 15;
    const CRASH_RETRY = 900;
    /** This many failures in a row, other than an unreachable source or database, pause the schedule. */
    const MAX_FAILURES = 7;
    /**
     * The next run is due, or is further away than any schedule can set it.
     * The second case is a clock that was ahead and has been corrected.
     */
    const DUE = 'rasEnabled=1 AND rsEnabled=1 AND (rasNext<=? OR rasNext>?)';

    /** @var \FOG\Items\AuditLog|false|null The audit row of the run in progress. */
    private static $header;

    /** @var callable|null fn(string $line), the log of the worker. */
    private static $log;

    public static function available(): bool
    {
        return [] !== DatabaseManager::tableColumns('remoteApplySchedules');
    }

    private static function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::$DB->link()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private static function mainServer(): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Scheduled Apply runs on the main server.'), 403);
        }
    }

    /**
     * A zero-wait lock covering the read and write, using the same session.
     * $busy is the refusal while another change holds the lock, or '' for the
     * one of Apply.
     */
    public static function withPeer(int $id, callable $work, string $busy = ''): array
    {
        self::mainServer();
        return self::withLock('peer:' . $id, $work, $busy);
    }

    private static function withLock(string $key, callable $work, string $busy = ''): array
    {
        $pdo = self::$DB->link();
        $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $name = 'fog-apply:' . sha1($database . '/' . $key);
        $get = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $get->execute([$name]);
        $acquired = 1 === (int)$get->fetchColumn();
        $get->closeCursor();
        if (!$acquired) {
            throw new \RuntimeException('' !== $busy ? $busy : _('An Apply is already running.'), 423);
        }
        $held = static function () use ($pdo, $name, $busy): void {
            $check = $pdo->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
            $check->execute([$name]);
            $owned = 1 === (int)$check->fetchColumn();
            $check->closeCursor();
            if (!$owned || $pdo !== self::$DB->link()) {
                throw new \RuntimeException(
                    '' !== $busy ? _('The database connection was lost. Nothing was saved. Try again.') : _('The Apply lock was lost.'),
                    503
                );
            }
        };
        try {
            return $work($held);
        } finally {
            try {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$name]);
                $release->closeCursor();
            } catch (\PDOException $error) {
                // A disconnected session has already released its lock.
            }
        }
    }

    /**
     * The parameters of DUE: now, and the furthest time a schedule can set (the
     * longest interval is 86400 seconds; 60 is slack).
     *
     * @return int[]
     */
    private static function dueTimes(): array
    {
        return [time(), time() + 86400 + 60];
    }

    private static function proof(array $peer, string $server): string
    {
        return hash('sha256', json_encode(
            [$server, $peer['rsURL'], $peer['rsPin'], $peer['rsTokenCipher']],
            JSON_THROW_ON_ERROR
        ));
    }

    /** Called only by the manual page after successful Apply, in its transaction. */
    public static function recordManual(int $id, array $peer, string $server): void
    {
        if (self::available()) {
            self::query('INSERT INTO remoteApplySchedules (rasRemoteID,rasManual) VALUES (?,?)'
                . ' ON DUPLICATE KEY UPDATE rasManual=VALUES(rasManual)', [$id,self::proof($peer, $server)]);
        }
    }

    public static function forget(int $id): void
    {
        if (self::available()) {
            self::query('DELETE FROM remoteApplySchedules WHERE rasRemoteID=?', [$id]);
        }
    }

    private static function row(int $id, bool $lock = false): array
    {
        return self::query('SELECT r.*,s.* FROM remoteServers r LEFT JOIN remoteApplySchedules s ON s.rasRemoteID=r.rsID'
            . ' WHERE r.rsID=?' . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    private static function ready(array $row): bool
    {
        return (int)$row['rsEnabled'] === 1 && '' !== (string)$row['rsPin']
            && ('' === (string)$row['rsPendingPin'] || $row['rsPendingPin'] === $row['rsPin'])
            && '' !== (string)$row['rsTokenCipher'];
    }

    /** Validate and store settings under the authority of the current operator. */
    public static function configure(int $id, bool $enabled, array $config): void
    {
        self::mainServer();
        /** @var User|null $operator */
        $operator = self::$FOGUser;
        if (!self::available() || Authorization::refuses('remoteserver.edit')
            || $operator === null || !$operator->isValid() || $operator->isDisabled()
        ) {
            throw new \RuntimeException(_('You cannot configure scheduled Apply.'), 403);
        }
        if ($config['interval'] < 5 || $config['interval'] > 1440 || (!$config['hosts'] && !$config['groups'])
            || $config['site'] < 0 || count($config['groupIds']) > RemoteApply::MAX_ROWS
        ) {
            throw new \RuntimeException(_('Choose a schedule from 5 minutes to 24 hours and at least one resource.'), 400);
        }
        if (!empty($config['imageAssignments']) && !$config['hosts']) {
            throw new \RuntimeException(_('Select hosts to apply image assignments.'), 400);
        }
        if (!empty($config['snapinAssignments']) && !$config['hosts']) {
            throw new \RuntimeException(_('Select hosts to apply Snapin assignments.'), 400);
        }
        if (!empty($config['printerAssignments']) && !$config['hosts']) {
            throw new \RuntimeException(_('Select hosts to apply printer assignments.'), 400);
        }
        if (!empty($config['hostSettings']) && !$config['hosts']) {
            throw new \RuntimeException(_('Select hosts to apply host deployment settings.'), 400);
        }
        foreach ($config['groupIds'] as $group) {
            if (!is_int($group) || $group < 1 || $group > 2147483647) {
                throw new \RuntimeException(_('Enter valid source group IDs.'), 400);
            }
        }
        $config['groupIds'] = array_values(array_unique($config['groupIds']));
        if ($enabled) {
            RemoteApply::schedulePermissions($config, true);
        }
        $config['user'] = (int)$operator->get('id');
        $config['revision'] = bin2hex(random_bytes(16));
        self::$DB->transaction(static function () use ($id, $enabled, $config): void {
            $row = self::row($id, true);
            if (!$row) {
                throw new \RuntimeException(_('No such server.'), 404);
            }
            $server = RemoteApply::expected($id);
            $proof = self::proof($row, $server);
            if ($enabled && ('' === $server || !self::ready($row) || $proof !== $row['rasManual'])) {
                throw new \RuntimeException(_('Complete a successful manual Apply from this pairing first.'), 409);
            }
            $config['server'] = $server;
            $config['proof'] = $proof;
            self::query(
                'INSERT INTO remoteApplySchedules (rasRemoteID,rasEnabled,rasConfig,rasNext,rasStatus) VALUES (?,?,?,?,?)'
                . ' ON DUPLICATE KEY UPDATE rasEnabled=VALUES(rasEnabled),rasConfig=VALUES(rasConfig),rasNext=VALUES(rasNext),'
                . " rasFailures=0,rasStatus=VALUES(rasStatus),rasSummary='{}'",
                [$id,(int)$enabled,json_encode($config, JSON_THROW_ON_ERROR),time() + 60 * $config['interval'], $enabled ? 'waiting' : 'off']
            );
            if (!Audit::record(['type' => 'remote.schedule.configure', 'subjectType' => 'remoteserver',
                'subjectID' => $id, 'text' => $enabled ? 'scheduled Apply enabled' : 'scheduled Apply disabled'])) {
                throw new \RuntimeException(_('The schedule change could not be audited.'));
            }
        });
    }

    /** Return the configuration and status to an operator with access to it. */
    public static function status(int $id): array
    {
        if (!self::available() || !Authorization::can('remoteserver.edit')) {
            return [];
        }
        $row = self::row($id);
        if (!$row) {
            return [];
        }
        $config = (array)json_decode((string)($row['rasConfig'] ?? ''), true);
        $owner = (int)($config['user'] ?? 0);
        $user = $owner ? new User($owner) : null;
        $canSee = Authorization::isUnrestricted() || ($owner > 0 && $owner === (int)self::$FOGUser->get('id'));
        if ($canSee && !Authorization::isUnrestricted() && $config) {
            try {
                RemoteApply::schedulePermissions($config);
            } catch (\RuntimeException $error) {
                $canSee = false;
            }
        }
        $status = (string)$row['rasStatus'];
        $enabled = (int)$row['rasEnabled'] === 1;
        // The next run pauses a schedule of another pairing or token. The card
        // says so now, not first after that run (#4405).
        if ($enabled && !self::pairMatches($row, $config)) {
            $status = 'pairing';
            $enabled = false;
        } elseif ($enabled && (int)$row['rasNext'] <= time()) {
            $status = 'due';
        }
        return [
            'ready' => '' !== (string)$row['rasManual'] && self::ready($row)
                && self::proof($row, RemoteApply::expected($id)) === $row['rasManual'],
            'enabled' => $enabled, 'status' => $status ?: 'off',
            'interval' => $config['interval'] ?? self::DEFAULT_MINUTES,
            'hosts' => $config['hosts'] ?? true, 'groups' => $config['groups'] ?? true,
            'imageAssignments' => $config['imageAssignments'] ?? false,
            'hostSettings' => $config['hostSettings'] ?? false,
            'snapinAssignments' => $config['snapinAssignments'] ?? false,
            'printerAssignments' => $config['printerAssignments'] ?? false,
            'groupIds' => $config['groupIds'] ?? [],
            'site' => $config['site'] ?? 0, 'next' => $enabled ? (int)$row['rasNext'] : 0,
            'attempt' => (int)$row['rasAttempt'], 'success' => (int)$row['rasSuccess'],
            'user' => $user && $user->isValid() ? (string)$user->get('name') : '',
            'summary' => $canSee ? (array)json_decode((string)$row['rasSummary'], true) : [],
        ];
    }

    /** Avoid booting a worker when there is no eligible schedule. */
    public static function hasDue(): bool
    {
        // The daemon can look before the schema step has run, and a table that
        // was not there is remembered for the life of the process.
        DatabaseManager::forgetTableColumns();
        return self::available() && (bool)self::query('SELECT 1 FROM remoteApplySchedules'
            . ' JOIN remoteServers ON rsID=rasRemoteID WHERE ' . self::DUE . ' LIMIT 1', self::dueTimes())
            ->fetchColumn();
    }

    /** Worker entry point. The optional reader is used by database fixtures. */
    public static function runDue(?callable $reader = null, ?callable $log = null): void
    {
        self::$log = $log;
        self::mainServer();
        if (!self::available()) {
            return;
        }
        try {
            self::withLock('worker', static function (callable $workerHeld) use ($reader): array {
                $due = self::query('SELECT rasRemoteID FROM remoteApplySchedules JOIN remoteServers ON rsID=rasRemoteID'
                    . ' WHERE ' . self::DUE . ' ORDER BY rasNext,rasRemoteID', self::dueTimes())
                    ->fetchAll(\PDO::FETCH_COLUMN);
                foreach ($due as $id) {
                    try {
                        self::withPeer((int)$id, static function (callable $peerHeld) use ($id, $workerHeld, $reader): array {
                            self::runOne((int)$id, $workerHeld, $peerHeld, $reader);
                            return [];
                        });
                    } catch (\RuntimeException $error) {
                        if ($error->getCode() !== 423) {
                            throw $error;
                        }
                    }
                }
                return [];
            });
        } catch (\RuntimeException $error) {
            if ($error->getCode() !== 423) {
                throw $error;
            }
        }
    }

    private static function runOne(int $id, callable $workerHeld, callable $peerHeld, ?callable $reader): void
    {
        $row = self::row($id);
        [$now, $limit] = self::dueTimes();
        if (!$row || !(int)$row['rasEnabled'] || !(int)$row['rsEnabled']
            || ((int)$row['rasNext'] > $now && (int)$row['rasNext'] <= $limit)
        ) {
            return;
        }
        $config = (array)json_decode((string)$row['rasConfig'], true);
        $attempt = time();
        if (1 !== self::query(
            "UPDATE remoteApplySchedules SET rasAttempt=?,rasNext=?,rasStatus='running'"
            . ' WHERE rasRemoteID=? AND rasConfig=? AND rasEnabled=1',
            [$attempt,$attempt + self::CRASH_RETRY,$id,$row['rasConfig']]
        )->rowCount()) {
            return;
        }
        $oldUser = self::$FOGUser;
        $oldAudit = Audit::current();
        self::$header = null;
        try {
            self::assumeUser($config);
            self::assertPair($row, $config);
            $read = null === $reader
                ? self::reader($row)
                : static fn (string $path): string => $reader($row, $path);
            $snapshot = RemoteApply::fetch(
                $read,
                $config['server'],
                RemoteApply::FETCH_SECONDS,
                !empty($config['imageAssignments']),
                !empty($config['hostSettings'])
            );
            $snapins = !empty($config['snapinAssignments']) ? self::snapins($read, $snapshot, $config) : null;
            $printers = !empty($config['printerAssignments']) ? self::printers($read, $snapshot, $config) : null;
            RemoteApply::apply(
                $id,
                $snapshot,
                $config['site'],
                static function () use ($id, $row, $config, $attempt, $workerHeld, $peerHeld): string {
                    $workerHeld();
                    $peerHeld();
                    $current = self::row($id, true);
                    if (!$current || (int)$current['rasEnabled'] !== 1 || $row['rasConfig'] !== $current['rasConfig']
                        || $attempt !== (int)$current['rasAttempt']
                    ) {
                        throw new \RuntimeException(_('The schedule changed during the read.'), 409);
                    }
                    self::assertPair($current, $config);
                    self::assumeUser($config);
                    if ((string)$current['rsPin'] !== (string)self::query(
                        'SELECT rapPin FROM remoteApplyPeers WHERE rapRemoteID=?',
                        [$id]
                    )->fetchColumn()) {
                        throw new \RuntimeException(_('Confirm the source certificate using manual Apply.'), 409);
                    }
                    // The changed fields attach to this row, as in a manual
                    // Apply. finish() removes it when nothing changed.
                    self::$header = Audit::record(['type' => 'remote.schedule.apply', 'subjectType' => 'remoteserver',
                        'subjectID' => $id, 'subjectLabel' => (string)$row['rsName'], 'authSource' => 'schedule',
                        'permission' => 'remoteserver.edit', 'text' => 'scheduled Remote FOG Apply']);
                    if (!self::$header) {
                        throw new \RuntimeException(_('The scheduled Apply could not be audited.'));
                    }
                    return (string)$current['rsPin'];
                },
                '',
                $config,
                static function (array $result, string $server, int $visibilityChanges) use ($id, $config, $row, $snapins, $printers, $workerHeld, $peerHeld): void {
                    $workerHeld();
                    $peerHeld();
                    if (!empty($config['snapinAssignments'])) {
                        $result += $snapins === null
                            ? ['snapinAssignmentsUnsupported' => true]
                            : self::applySnapins($id, $server, (string)$row['rsPin'], $snapins, $workerHeld, $peerHeld);
                    }
                    if (!empty($config['printerAssignments'])) {
                        $result += $printers === null
                            ? ['printerAssignmentsUnsupported' => true]
                            : self::applyPrinters($id, $server, (string)$row['rsPin'], $printers, $workerHeld, $peerHeld);
                    }
                    self::finish($result, $id, $config, $visibilityChanges);
                }
            );
        } catch (\Throwable $error) {
            $workerHeld();
            $peerHeld();
            if (null !== self::$log) {
                (self::$log)(sprintf(_('The scheduled Apply from %1$s failed: %2$s'), (string)$row['rsName'], $error->getMessage()));
            }
            // PDOException::getCode() is an SQLSTATE string, not a number.
            self::fail($id, $row, $config, $attempt, $error instanceof \PDOException ? 503 : (int)$error->getCode());
        } finally {
            Audit::restoreCurrent($oldAudit);
            self::$FOGUser = $oldUser;
            Authorization::resetCache();
            SiteScope::forgetCaches();
        }
    }

    /** Read assignments and the catalog before any destination transaction. */
    private static function snapins(callable $read, array $snapshot, array $config): ?array
    {
        $server = $snapshot['serverId'];
        $records = RemoteHostSnapinApply::fetch($read, $server, true);
        if ($records === null) {
            return null;
        }
        $records = self::selectAssignmentRecords($records, $snapshot, $config);
        // The metadata Apply below may create hosts. Assignments require an
        // existing canonical match before the scheduler fetches the catalog.
        $visible = array_fill_keys(array_column(RemoteHostAssignments::hosts($records), 'id'), true);
        $apply = array_intersect_key($records, $visible);
        $catalog = RemoteHostSnapinApply::catalog(
            static function (int $after) use ($read): array {
                $path = '/api/v1/snapintransfer' . ($after > 0 ? '?after=' . $after : '');
                $page = json_decode($read($path), true);
                return RemoteSnapinSource::catalogPage(is_array($page) ? $page : null, $after);
            },
            self::assignmentIds($apply)
        );
        return ['apply' => $apply, 'catalog' => $catalog, 'records' => $records];
    }

    private static function printers(callable $read, array $snapshot, array $config): ?array
    {
        $server = $snapshot['serverId'];
        $records = RemoteHostPrinterApply::fetch($read, $server, true);
        if ($records === null) {
            return null;
        }
        $records = self::selectAssignmentRecords($records, $snapshot, $config);
        $visible = array_fill_keys(array_column(RemoteHostAssignments::hosts($records), 'id'), true);
        $apply = array_intersect_key($records, $visible);
        $catalog = RemoteHostPrinterApply::catalog(
            static function (int $after) use ($read): array {
                $path = RemotePrinterCatalog::PATH . ($after > 0 ? '?after=' . $after : '');
                return RemotePrinterCatalog::decode($read($path), $after);
            },
            $server,
            self::assignmentIds($apply)
        );
        return ['apply' => $apply, 'catalog' => $catalog, 'records' => $records];
    }

    private static function selectAssignmentRecords(array $records, array $snapshot, array $config): array
    {
        $server = $snapshot['serverId'];
        if ($config['groupIds']) {
            [$selected] = RemoteApply::select($snapshot['collections'], $snapshot['refused'], $server, ['groups' => true] + $config);
            $origins = [];
            foreach ($selected['groupassociation'] as $member) {
                $host = $member['host'];
                $origins[$host['serverId']][$host['id']] = true;
            }
            $records = array_filter(
                $records,
                static fn (?array $record, int $id): bool => $record === null
                    ? isset($selected['host'][$id])
                    : isset($origins[$record['origin']['serverId']][$record['origin']['id']]),
                ARRAY_FILTER_USE_BOTH
            );
        }
        return $records;
    }

    private static function assignmentIds(array $records): array
    {
        $ids = [];
        foreach ($records as $record) {
            foreach ($record['assignments'] as $id) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    /** Called under the same peer lock and transaction as the metadata Apply. */
    private static function applySnapins(
        int $peer,
        string $server,
        string $pin,
        array $snapins,
        callable $workerHeld,
        callable $peerHeld
    ): array {
        $lock = static function () use ($pin, $workerHeld, $peerHeld): string {
            $workerHeld();
            $peerHeld();
            return $pin;
        };
        $changed = 0;
        $pending = 0;
        foreach ($snapins['apply'] as $id => $record) {
            try {
                $result = RemoteHostSnapinApply::take(
                    $peer,
                    $server,
                    $id,
                    $record['origin'],
                    $record['assignments'],
                    $snapins['catalog'],
                    $lock,
                    '',
                    [],
                    true
                );
                $changed += $result['applied'];
                $pending += $result['pending'];
            } catch (\RuntimeException $error) {
                if ($error->getCode() !== 404) {
                    throw $error;
                }
                // The host no longer resolves within the executing user's scope.
            }
        }
        return ['snapinChanges' => $changed, 'snapinPending' => $pending,
            'snapinWithheld' => RemoteHostSnapinApply::withheld($snapins['records'], $server)];
    }

    /** Apply direct printer references under the metadata transaction and peer lock. */
    private static function applyPrinters(
        int $peer,
        string $server,
        string $pin,
        array $printers,
        callable $workerHeld,
        callable $peerHeld
    ): array {
        $lock = static function () use ($pin, $workerHeld, $peerHeld): string {
            $workerHeld();
            $peerHeld();
            return $pin;
        };
        $changed = 0;
        $pending = 0;
        foreach ($printers['apply'] as $id => $record) {
            try {
                $result = RemoteHostPrinterApply::take($peer, $server, $id, $record, $printers['catalog'], $lock, '', true);
                $changed += $result['applied'];
                $pending += $result['pending'];
            } catch (\RuntimeException $error) {
                if ($error->getCode() !== 404) {
                    throw $error;
                }
                // The host no longer resolves within the executing user's scope.
            }
        }
        return ['printerChanges' => $changed, 'printerPending' => $pending,
            'printerWithheld' => RemoteHostSnapinApply::withheld($printers['records'], $server)];
    }

    private static function assumeUser(array $config): void
    {
        $user = new User((int)($config['user'] ?? 0));
        if (!$user->isValid() || $user->isDisabled()) {
            throw new \RuntimeException(_('The schedule user is disabled or no longer exists.'), 403);
        }
        self::$FOGUser = $user;
        Authorization::resetCache();
        SiteScope::forgetCaches();
        try {
            RemoteApply::schedulePermissions($config);
        } catch (\RuntimeException $error) {
            // A permission read that failed is not a permission that was removed.
            throw Authorization::permissionsUnreadable((int)$user->get('id'))
                || SiteScope::sitesUnreadable((int)$user->get('id'))
                ? new \RuntimeException(_('The permissions of the schedule user could not be read.'), 503, $error)
                : $error;
        }
    }

    /** Whether the server still has the pairing and token the schedule was saved with. */
    private static function pairMatches(array $row, array $config): bool
    {
        $server = RemoteApply::expected((int)$row['rsID']);
        return self::ready($row) && '' !== $server && $server === ($config['server'] ?? '')
            && self::proof($row, $server) === ($config['proof'] ?? '');
    }

    private static function assertPair(array $row, array $config): void
    {
        if (!self::pairMatches($row, $config)) {
            throw new \RuntimeException(_('The pairing needs a new manual Apply.'), 409);
        }
    }

    private static function reader(array $row): callable
    {
        $url = rtrim((string)$row['rsURL'], '/');
        $checked = RemotePull::urlAllowed($url);
        $token = RemoteSecret::decrypt($row['rsTokenCipher']);
        if (null === $token) {
            throw new \RuntimeException(_('The HTTPS pairing is unavailable.'), 409);
        }
        if (null === $checked) {
            // The usual cause is a name server that does not answer.
            throw new \RuntimeException(_('The source address could not be resolved.'), 503);
        }
        $options = RemotePull::curlOptions((string)$row['rsPin'], $checked, $token, ['Accept: application/json'])
            + [CURLOPT_TIMEOUT => 15];
        return static function (string $path) use ($url, $options): string {
            $body = '';
            $response = ImagePull::fetch($url . $path, $options, static function ($chunk, $status) use (&$body): bool {
                if (200 !== $status || strlen($body) + strlen($chunk) > 32 * 1024 * 1024) {
                    return false;
                }
                $body .= $chunk;
                return true;
            });
            $status = (int)($response['status'] ?? 0);
            $errno = (int)($response['errno'] ?? 0);
            if (RemotePull::CURLE_PIN === $errno || in_array($status, [400,401,403,404,409], true)) {
                throw new \RuntimeException(_('The source pairing or export requires review.'), 409);
            }
            if ($status !== 200 || $errno !== 0 || '' !== (string)($response['error'] ?? '')) {
                throw new \RuntimeException(_('The source export is temporarily unavailable.'), 503);
            }
            return $body;
        };
    }

    private static function finish(array $result, int $id, array $config, int $visibilityChanges): void
    {
        $counts = ['created' => $result['created'], 'updated' => $result['updated'], 'conflicts' => count($result['conflicts']),
            'pending' => count($result['pending']), 'missing' => count($result['missing']),
            // Stored and shown, but nothing to review here.
            'unshared' => $result['unshared'],
            'imageAssignmentsUnsupported' => !empty($result['imageAssignmentsUnsupported']),
            'hostSettingsUnsupported' => !empty($result['hostSettingsUnsupported'])]
            + array_intersect_key($result, array_flip([
                'snapinChanges', 'snapinPending', 'snapinWithheld', 'snapinAssignmentsUnsupported',
                'printerChanges', 'printerPending', 'printerWithheld', 'printerAssignmentsUnsupported',
            ]));
        $changed = $counts['created'] + $counts['updated'] + $visibilityChanges;
        if ($changed) {
            self::query('UPDATE auditLog SET alAffectedCount=? WHERE alID=?', [$changed, (int)self::$header->get('id')]);
        } else {
            // In the transaction that wrote the row, so no reader ever saw it.
            self::query('DELETE FROM auditLog WHERE alID=?', [(int)self::$header->get('id')]);
        }
        $now = time();
        self::query(
            'UPDATE remoteApplySchedules SET rasSuccess=?,rasNext=?,rasFailures=0,rasStatus=?,rasSummary=? WHERE rasRemoteID=?',
            [$now,$now + 60 * $config['interval'],
                $counts['conflicts'] || $counts['pending'] || $counts['missing']
                    || !empty($counts['snapinPending']) || !empty($counts['snapinWithheld'])
                    || !empty($counts['printerPending']) || !empty($counts['printerWithheld']) ? 'review' : 'success',
                json_encode($counts, JSON_THROW_ON_ERROR),$id]
        );
    }

    /**
     * Retry later, or pause for a person. 403, 409 and 410 (a selected group
     * that is gone) need a decision, so they pause at once. An unreachable
     * source or database is tried again without end. Any other failure, such
     * as an export that changed during the read, pauses after MAX_FAILURES.
     * The two kinds have their own status, and a change of kind starts the
     * count again. So a long outage does not count toward the pause.
     */
    private static function fail(int $id, array $row, array $config, int $attempt, int $code): void
    {
        $kind = in_array($code, [429,503,504], true) ? 'retry' : 'fault';
        $failures = min(self::MAX_FAILURES, ($kind === $row['rasStatus'] ? (int)$row['rasFailures'] : 0) + 1);
        $retry = 'retry' === $kind
            || (!in_array($code, [403,409,410], true) && $failures < self::MAX_FAILURES);
        $next = $retry ? time() + min(3600, 60 * (2 ** $failures)) + random_int(0, 30) : 0;
        $status = $retry ? $kind : ([403 => 'permission', 409 => 'pairing', 410 => 'group', 502 => 'export'][$code] ?? 'error');
        self::$DB->transaction(static function () use ($id, $row, $config, $attempt, $retry, $next, $failures, $status): void {
            $changed = self::query(
                'UPDATE remoteApplySchedules SET rasEnabled=?,rasNext=?,rasFailures=?,rasStatus=?'
                . ' WHERE rasRemoteID=? AND rasConfig=? AND rasAttempt=? AND rasEnabled=1',
                [(int)$retry,$next,$failures,$status,$id,$row['rasConfig'],$attempt]
            )->rowCount();
            if ($retry || 1 !== $changed) {
                return;
            }
            $user = new User((int)($config['user'] ?? 0));
            // The user can be the reason for the pause, so the row names them itself.
            if (!Audit::record(['type' => 'remote.schedule.pause', 'subjectType' => 'remoteserver',
                'subjectID' => $id, 'subjectLabel' => (string)$row['rsName'], 'authSource' => 'schedule',
                'createdBy' => $user->isValid() ? (string)$user->get('name') : 'user ID ' . (int)($config['user'] ?? 0),
                'permission' => 'remoteserver.edit', 'outcome' => Audit::FAILED,
                'text' => 'scheduled Apply paused: ' . $status]) && null !== self::$log) {
                // To stop matters more than the row, so the pause stays.
                (self::$log)(sprintf(_('The pause of the schedule for %1$s could not be audited: %2$s'), (string)$row['rsName'], $status));
            }
        });
    }
}
