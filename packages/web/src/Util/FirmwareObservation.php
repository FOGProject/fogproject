<?php
/**
 * Final firmware evidence for one live deployment attempt (#3148).
 *
 * PHP version 7.4+
 *
 * @category Firmware
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\HostFirmware;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\TaskManager;
use FOG\Net\ContentToken;
use FOG\Net\ReportToken;
use FOG\Service\NodeWrites;

/**
 * Keeps preparation and final scan data with the active task, independently
 * of the advisory host inventory and of the automatic update policy.
 */
class FirmwareObservation extends FOGBase
{
    /** Rotate a required boot's report and revoke its old image offer together. */
    public static function newBoot(Task $task, bool $asked): string
    {
        return self::$DB->retryTransaction(static function () use ($task, $asked): string {
            $id = (int)$task->get('id');
            if (!(new TaskManager())->lockLive($id)) {
                throw new \RuntimeException('The deployment ended before the new boot.');
            }
            $locked = new Task($id);
            self::_revokeOffer($locked);
            return ReportToken::forTask($locked, $asked);
        });
    }

    /** End the image offer of an earlier admission. The caller holds the task lock. */
    private static function _revokeOffer(Task $task): void
    {
        if (!ContentToken::storeTaskHash($task, 'readTokenHash', '', ContentToken::defaultIo())) {
            throw new \RuntimeException('Could not revoke the previous image offer.');
        }
    }

    /**
     * Mark an attempt ready for a verification report. The caller must be
     * the authorized prepare step before deployment admission.
     *
     * @param int    $taskID the active deployment task
     * @param int    $hostID the registered host resolved by the server
     * @param string $token  the current report credential
     * @param callable|null $onPrepared record a newly prepared attempt
     *
     * @return bool whether this attempt can submit an observation
     */
    public static function prepare(int $taskID, int $hostID, string $token, ?callable $onPrepared = null): bool
    {
        return self::$DB->retryTransaction(static function () use ($taskID, $hostID, $token, $onPrepared): bool {
            $attempt = self::_lockAttempt($taskID, $hostID, $token);
            if (null === $attempt) {
                return false;
            }
            // An admitted attempt is over: this is a second deploy in the same
            // boot. A repeat after a lost answer is not admitted yet, and
            // keeps what it has.
            if (null === $attempt['observation'] || true === ($attempt['observation']['admitted'] ?? false)) {
                self::_revokeOffer(new Task($taskID));
                self::_save($taskID, $attempt['hash'], null);
                if (null !== $onPrepared) {
                    $onPrepared();
                }
            }
            return true;
        });
    }

    /**
     * Store the final scan of a prepared attempt. Accept a repeat of the
     * same observation when FOS lost the acknowledgment.
     *
     * @param int    $taskID the active deployment task
     * @param int    $hostID the registered host resolved by the server
     * @param string $token  the current report credential
     * @param string $scan   the decoded device report
     *
     * @return bool whether the report was accepted
     */
    public static function record(int $taskID, int $hostID, string $token, string $scan): bool
    {
        $devices = HostFirmware::parseVerification($scan);
        if (null === $devices) {
            return false;
        }
        $fields = array_fill_keys(['name', 'guids', 'version', 'versionFormat'], true);
        $devices = array_map(static function (array $device) use ($fields): array {
            $guids = explode("\n", $device['guids']);
            sort($guids, SORT_STRING);
            $device['guids'] = implode("\n", $guids);
            return array_intersect_key($device, $fields);
        }, $devices);
        // A repeated scan can list the same devices in another order.
        usort($devices, static function (array $a, array $b): int {
            return strcmp(serialize($a), serialize($b));
        });
        return self::$DB->retryTransaction(static function () use ($taskID, $hostID, $token, $devices): bool {
            $attempt = self::_lockAttempt($taskID, $hostID, $token);
            if (null === $attempt || null === $attempt['observation']) {
                return false;
            }
            $previous = $attempt['observation']['devices'];
            if (null !== $previous) {
                return $previous === $devices;
            }
            self::_save($taskID, $attempt['hash'], $devices);
            return true;
        });
    }

    /**
     * Read current evidence for the given attempt. Admission calls this
     * inside the transaction that admits the task, while the lock is held.
     *
     * @param int    $taskID the active deployment task
     * @param int    $hostID the registered host resolved by the server
     * @param string $token  the current report credential
     *
     * @return array pending flag and final device rows for FirmwareCompliance
     */
    public static function forAttempt(int $taskID, int $hostID, string $token): array
    {
        return self::$DB->retryTransaction(static function () use ($taskID, $hostID, $token): array {
            $attempt = self::_lockAttempt($taskID, $hostID, $token);
            $observation = $attempt['observation'] ?? null;
            $devices = $observation['devices'] ?? null;
            return ['pending' => null !== $observation && null === $devices, 'devices' => $devices];
        });
    }

    /**
     * Record admission for the current attempt under the caller's task lock.
     * The same transaction must commit the imaging handoff.
     *
     * @return array status and per-GUID results from the admission decision
     */
    public static function admit(int $taskID, int $hostID, string $token, array $minimums): array
    {
        $attempt = self::_lockAttempt($taskID, $hostID, $token);
        $observation = $attempt['observation'] ?? null;
        $devices = $observation['devices'] ?? null;
        $verdict = FirmwareCompliance::evaluate($minimums, $devices, null !== $observation && null === $devices);
        if (FirmwareCompliance::COMPLIANT === $verdict['status'] && null !== $observation) {
            $observation['admitted'] = true;
            self::_store($taskID, $observation);
        }
        return $verdict;
    }

    /**
     * Keep the reason of a refusal, so a lost answer can be given again. Call
     * it in the transaction that ends the task: the task is locked there, and
     * no longer live for _lockAttempt().
     */
    public static function refuse(int $taskID, string $hash, string $reason): void
    {
        self::_store($taskID, ['hash' => $hash, 'observedAt' => null, 'devices' => null, 'refused' => $reason]);
    }

    /**
     * The reason that ended the newest task of a host, when a firmware refusal
     * did and the token is the one of that attempt.
     *
     * @param int    $hostID the resolved host
     * @param string $token  the report credential
     *
     * @return string the reason, or '' for everything else
     */
    public static function refusedReason(int $hostID, string $token): string
    {
        if ($hostID < 1) {
            return '';
        }
        $query = self::$DB->link()->prepare(
            'SELECT `taskStateID`, `taskTypeID`, `taskReportTokenHash`, `taskFirmwareVerification` FROM `tasks` '
            . 'WHERE `taskHostID` = ? ORDER BY `taskID` DESC LIMIT 1'
        );
        if (false === $query || !$query->execute([$hostID])) {
            throw new \RuntimeException('Could not read the task firmware refusal.');
        }
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (!$row || (int)self::getFailedState() !== (int)$row['taskStateID']
            || !in_array((int)$row['taskTypeID'], TaskType::deployIDs(), true)
            || '' !== ReportToken::refusalForHash((string)$row['taskReportTokenHash'], $token)
        ) {
            return '';
        }
        $stored = json_decode((string)$row['taskFirmwareVerification'], true);
        return is_array($stored) && ($stored['hash'] ?? '') === $row['taskReportTokenHash']
            ? (string)($stored['refused'] ?? '')
            : '';
    }

    /**
     * Run a read-token offer while the admitted report attempt is still current.
     * An initial boot or a replaced token cannot use this path.
     */
    public static function withAdmission(int $taskID, int $hostID, string $token, callable $offer)
    {
        return self::$DB->retryTransaction(static function () use ($taskID, $hostID, $token, $offer) {
            $attempt = self::_lockAttempt($taskID, $hostID, $token);
            $observation = $attempt['observation'] ?? [];
            return true === ($observation['admitted'] ?? false) ? $offer() : null;
        });
    }

    /**
     * Lock through the native task lifecycle, then validate the stored
     * credential, type and host against the fresh database row.
     *
     * @param int    $taskID the task to lock
     * @param int    $hostID the resolved host
     * @param string $token  the report credential
     *
     * @return array|null hash and observation for this attempt, or refusal
     */
    private static function _lockAttempt(int $taskID, int $hostID, string $token): ?array
    {
        if (NodeWrites::active() || $hostID < 1 || !(new TaskManager())->lockLive($taskID)) {
            return null;
        }
        $query = self::$DB->link()->prepare(
            'SELECT `taskTypeID`, `taskReportTokenHash`, `taskFirmwareVerification` FROM `tasks` '
            . 'WHERE `taskID` = ? AND `taskHostID` = ? FOR UPDATE'
        );
        if (false === $query || !$query->execute([$taskID, $hostID])) {
            throw new \RuntimeException('Could not read the task firmware observation.');
        }
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (!$row || '' !== ReportToken::refusalForHash($row['taskReportTokenHash'], $token)
            || !in_array((int)$row['taskTypeID'], TaskType::deployIDs(), true)
        ) {
            return null;
        }
        $observation = json_decode((string)$row['taskFirmwareVerification'], true);
        if (!is_array($observation) || ($observation['hash'] ?? '') !== $row['taskReportTokenHash']
            || !array_key_exists('devices', $observation)
            || (null !== $observation['devices'] && !is_array($observation['devices']))
        ) {
            $observation = null;
        }
        return ['hash' => $row['taskReportTokenHash'], 'observation' => $observation];
    }

    /**
     * Store one private task record with a server timestamp for a final scan.
     * Call this with the live task locked and its credential verified.
     *
     * @param int        $taskID  the locked task
     * @param string     $hash    the current report token hash
     * @param array|null $devices the final device rows, or null during preparation
     *
     * @return void
     */
    private static function _save(int $taskID, string $hash, ?array $devices): void
    {
        self::_store($taskID, [
            'hash' => $hash,
            'observedAt' => null === $devices ? null : self::storageNow(),
            'devices' => $devices,
        ]);
    }

    private static function _store(int $taskID, array $observation): void
    {
        $data = json_encode($observation, JSON_THROW_ON_ERROR);
        $query = self::$DB->link()->prepare('UPDATE `tasks` SET `taskFirmwareVerification` = ? WHERE `taskID` = ?');
        if (false === $query || !$query->execute([$data, $taskID])) {
            throw new \RuntimeException('Could not save the task firmware observation.');
        }
    }
}
