<?php

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\TaskManager;
use FOG\Net\ReportToken;
use FOG\Net\TaskBootArm;
use FOG\Service\NodeWrites;
use FOG\Webhook\Outbox;

/** Registered, read-only BIOS discovery and comparison. */
final class BiosProfileTask extends FOGBase
{
    public const MAX_REPORT = 524288;
    private const ATTEMPT_SECONDS = 600;

    public static function isBiosTask(Task $task): bool
    {
        return (int)$task->get('typeID') === TaskType::BIOS_PROFILE_COMPARE
            && $task->getTaskType()->get('kernelArgs') === 'mode=biosprofile';
    }

    /** @return array<string, mixed>|null */
    public static function result(int $taskID): ?array
    {
        $statement = self::_query(
            'SELECT `bptResult` FROM `biosProfileTasks` WHERE `bptTaskID` = ?',
            [$taskID]
        );
        $result = $statement->fetchColumn();
        $statement->closeCursor();
        return is_string($result) ? (array)json_decode($result, false, 16, JSON_THROW_ON_ERROR) : null;
    }

    /** Confirm that a native check-in is for the registered BIOS task. */
    public static function assertCheckIn(Task $task, Host $host, int $taskID, string $token, string $address): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('BIOS profile check-in is not authorized.'), 403);
        }
        $statement = self::_query('SELECT `bptModelID` FROM `biosProfileTasks` WHERE `bptTaskID` = ?', [$taskID]);
        $modelID = (int)$statement->fetchColumn();
        $statement->closeCursor();
        if ($taskID !== (int)$task->get('id') || !self::_modelMatches((int)$host->get('hardwareModelID'), $modelID)
            || (int)$task->get('hostID') !== (int)$host->get('id') || $host->isMaintenanceOnly()
            || !TaskBootArm::reportAddressMatches((string)$task->get('bootIP'), $address)
            || ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token) !== ''
        ) {
            throw new \RuntimeException(_('BIOS profile check-in is not authorized.'), 403);
        }
    }

    /**
     * Native model deletion clears the host's model assignment. Only this
     * case allows a task to finish with its historical model and revision.
     */
    private static function _modelMatches(int $current, int $pinned): bool
    {
        if ($pinned < 1 || $current > 0) {
            return $pinned > 0 && $pinned === $current;
        }
        $model = self::_query('SELECT `hwmID` FROM `hardwareModels` WHERE `hwmID` = ?', [$pinned]);
        $deleted = $model->fetchColumn() === false;
        $model->closeCursor();
        return $deleted;
    }

    /**
     * Queue a native task. Null selects the model default; zero requests only
     * discovery. A positive revision must belong to this host's current model.
     */
    public static function prepare(Host $host, ?int $revisionID): array
    {
        $modelID = self::_lockModel($host);
        $revision = $revisionID === 0 ? null : BiosProfileCatalog::revision($modelID, $revisionID);
        if ($revisionID > 0 && $revision === null) {
            throw new DeployRefused(_('The revision does not belong to this host model.'));
        }
        if ($host->get('task')->isValid()) {
            throw new DeployRefused(_('This host already has an active task.'));
        }
        return [$modelID, $revision['id'] ?? null];
    }

    /** Pin a revision for every entry point that queues the native task. */
    public static function bind(int $taskID, array $selection): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Queue BIOS profile tasks on the main server.'), 403);
        }
        self::_query(
            'INSERT INTO `biosProfileTasks` (`bptTaskID`, `bptModelID`, `bptRevisionID`) VALUES (?, ?, ?)',
            [$taskID, $selection[0], $selection[1]]
        );
    }

    /** Serialize task creation with changes to the host's model assignment. */
    private static function _lockModel(Host $host): int
    {
        if (NodeWrites::active() || !$host->isValid() || $host->isMaintenanceOnly()) {
            throw new DeployRefused(_('Queue the BIOS profile task on a registered host.'));
        }
        $hostID = (int)$host->get('id');
        $row = self::_query('SELECT `hostHardwareModelID` FROM `hosts` WHERE `hostID` = ? FOR UPDATE', [$hostID]);
        $modelID = (int)$row->fetchColumn();
        $row->closeCursor();
        $model = self::_query('SELECT `hwmID` FROM `hardwareModels` WHERE `hwmID` = ? FOR UPDATE', [$modelID]);
        $exists = $model->fetchColumn();
        $model->closeCursor();
        if ($modelID < 1 || $exists === false) {
            throw new DeployRefused(_('Assign a hardware model before starting a BIOS profile task.'));
        }
        return $modelID;
    }

    /**
     * Start or finish the specific native report-token attempt. The caller
     * resolves the registered host through the normal FOS lookup.
     *
     * @return array<string, mixed>
     */
    public static function exchange(
        Host $host,
        int $taskID,
        string $token,
        string $address,
        ?int $revisionID,
        ?string $observation,
        ?bool &$shutdown = null
    ): array {
        if (NodeWrites::active() || !$host->isValid() || $host->isMaintenanceOnly()) {
            throw new \RuntimeException(_('BIOS profile task not authorized.'), 403);
        }
        return self::$DB->retryTransaction(static function () use (
            $host,
            $taskID,
            $token,
            $address,
            $revisionID,
            $observation,
            &$shutdown
        ): array {
            $hostID = (int)$host->get('id');
            $model = self::_query(
                'SELECT `hostHardwareModelID` FROM `hosts` WHERE `hostID` = ? FOR UPDATE',
                [$hostID]
            );
            $modelID = (int)$model->fetchColumn();
            $model->closeCursor();
            $live = (new TaskManager())->lockLive([$taskID]);
            $task = new Task($taskID);
            $hash = (string)$task->get('reportTokenHash');
            if (!$task->isValid() || (int)$task->get('hostID') !== $hostID
                || !self::isBiosTask($task)
                || !TaskBootArm::reportAddressMatches((string)$task->get('bootIP'), $address)
                || ReportToken::refusalForHash($hash, $token) !== ''
            ) {
                throw new \RuntimeException(_('BIOS profile task not authorized.'), 403);
            }
            $context = self::_query(
                'SELECT * FROM `biosProfileTasks` WHERE `bptTaskID` = ? FOR UPDATE',
                [$taskID]
            )->fetch(\PDO::FETCH_ASSOC);
            if (!$context || !$live || (int)$task->get('stateID') !== (int)TaskState::getProgressState()
                || !self::_modelMatches($modelID, (int)$context['bptModelID']) || $context['bptResult'] !== null
            ) {
                throw new \RuntimeException(_('The registered BIOS profile task is no longer current.'), 409);
            }
            $pinned = (int)$context['bptRevisionID'];
            $saved = $pinned > 0 ? BiosProfileCatalog::pinnedRevision($pinned) : null;
            if ($pinned > 0 && $saved === null) {
                throw new \RuntimeException(_('The pinned BIOS profile is unavailable.'), 409);
            }
            $profile = $saved === null ? null : json_decode($saved['body'], true, 16, JSON_THROW_ON_ERROR);
            if ($observation === null) {
                // Re-fetching the same attempt does not extend its deadline.
                if ($context['bptAttempt'] !== $hash) {
                    self::_query(
                        'UPDATE `biosProfileTasks` SET `bptStarted` = ?, `bptAttempt` = ? WHERE `bptTaskID` = ?',
                        [time(), $hash, $taskID]
                    );
                } elseif (time() - (int)$context['bptStarted'] > self::ATTEMPT_SECONDS) {
                    throw new \RuntimeException(_('The BIOS profile attempt expired.'), 409);
                }
                return ['task' => $taskID, 'revision' => $pinned, 'profile' => $profile];
            }
            if ($revisionID !== $pinned || $context['bptAttempt'] !== $hash
                || time() - (int)$context['bptStarted'] > self::ATTEMPT_SECONDS
            ) {
                throw new \RuntimeException(_('The BIOS profile revision or attempt no longer matches.'), 409);
            }
            if (strlen($observation) > self::MAX_REPORT) {
                throw new \InvalidArgumentException(_('The BIOS observation is too large.'), 413);
            }
            $report = json_decode($observation, true, 16);
            if (!is_array($report) || ($report['schema'] ?? null) !== 1
                || (isset($report['unsupported']) && $report['unsupported'] !== true)
            ) {
                throw new \InvalidArgumentException(_('The BIOS observation is invalid.'), 422);
            }
            $providers = BiosProfileComparison::observations($report);
            $provider = $profile['target']['provider'] ?? '';
            $snapshot = $providers[$provider] ?? null;
            $target = $snapshot['target'] ?? [];
            $sameTarget = $profile === null || BiosProfileComparison::targetMatches($profile['target'], $target);
            $desired = $profile['desired'] ?? [];
            foreach ($snapshot['settings'] ?? [] as $field) {
                $desired[$field['id']] = $desired[$field['id']] ?? ['mode' => 'unmanaged'];
            }
            $comparison = $profile === null ? [] : BiosProfileComparison::compare(
                $profile['target'],
                $desired,
                ['schema' => 1, 'settings' => $snapshot['settings'] ?? []] + $target
            );
            $status = !$providers ? 'unsupported' : (!$sameTarget ? 'target-changed' : ($profile === null ? 'observed' : 'compared'));
            $result = [
                'revision' => $pinned,
                'status' => $status,
                'settings' => (object)$comparison,
                'observedTargets' => array_column($providers, 'target'),
            ];
            $body = json_encode($result, JSON_THROW_ON_ERROR);
            $summary = json_encode([
                'revision' => $pinned,
                'status' => $status,
                'counts' => array_count_values(array_column($comparison, 'status')),
            ], JSON_THROW_ON_ERROR);
            $failed = in_array($status, ['unsupported', 'target-changed'], true);
            $modelRow = self::_query('SELECT `hwmID` FROM `hardwareModels` WHERE `hwmID` = ? FOR UPDATE', [$modelID]);
            $observationModelID = $modelRow->fetchColumn() === false ? null : $modelID;
            $modelRow->closeCursor();
            $ended = $task->endOnce(
                $failed ? TaskState::getFailedState() : TaskState::getCompleteState(),
                $failed ? Outbox::TASK_FAILED : Outbox::TASK_COMPLETED,
                $failed ? [] : ['pct' => 100, 'percent' => 100],
                static function () use ($providers, $task, $taskID, $hostID, $observationModelID, $body, $summary): void {
                    if ($providers) {
                        self::_query(
                            'INSERT INTO `biosProfileObservations` '
                            . '(`bpoTaskID`, `bpoHostID`, `bpoModelID`, `bpoObserved`, `bpoBody`) VALUES (?, ?, ?, ?, ?)',
                            [$taskID, $hostID, $observationModelID, time(), json_encode($providers, JSON_THROW_ON_ERROR)]
                        );
                    }
                    self::_query(
                        'UPDATE `biosProfileTasks` SET `bptResult` = ? WHERE `bptTaskID` = ?',
                        [$body, $taskID]
                    );
                    if (!TaskLog::recordState($task, _('BIOS profile evidence') . ' ' . $summary)) {
                        throw new \PDOException('Could not record the BIOS profile result.');
                    }
                }
            );
            if ($ended !== true) {
                throw new \RuntimeException(_('Could not finish the BIOS profile task.'), 409);
            }
            $shutdown = (bool)$task->get('shutdown');
            return $result;
        });
    }

    /** @param array<int, int|string|null> $parameters */
    private static function _query(string $sql, array $parameters): \PDOStatement
    {
        $statement = self::$DB->link()->prepare($sql);
        if ($statement === false || !$statement->execute($parameters)) {
            throw new \RuntimeException(_('Could not access the BIOS profile task.'), 500);
        }
        return $statement;
    }
}
