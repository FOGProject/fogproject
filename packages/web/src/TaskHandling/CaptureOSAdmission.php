<?php

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\OS;
use FOG\Items\Task;
use FOG\Managers\TaskManager;
use FOG\Net\ReportToken;
use FOG\Util\CaptureOS;

/**
 * Bind one OS decision to the live capture, its report token and its source disk.
 */
final class CaptureOSAdmission extends FOGBase
{
    /**
     * Return a receipt only for the current capture boot.
     */
    public static function authorize(
        Task $task,
        Image $image,
        string $token,
        string $disk,
        string $sequence,
        ?string $document,
        bool $admit = false,
        bool $menuCapture = false,
        ?int $manualOS = null
    ): ?array {
        if (!$task->isCapture() || !preg_match('~\A/dev/[a-zA-Z0-9._-]+\z~D', $disk)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $sequence)
        ) {
            return null;
        }
        $taskID = (int)$task->get('id');
        $imageID = (int)$image->get('id');
        return self::$DB->retryTransaction(
            static function () use (
                $task,
                $taskID,
                $imageID,
                $token,
                $disk,
                $sequence,
                $document,
                $admit,
                $menuCapture,
                $manualOS
            ): ?array {
                if (!(new TaskManager())->lockLive($taskID)) {
                    return null;
                }
                $query = self::$DB->link()->prepare(
                    'SELECT t.taskHostID, t.taskImageID, t.taskTypeID, t.taskReportTokenHash, '
                    . 't.taskCaptureOS, i.imageOSID, i.imageDetectOS FROM tasks t '
                    . 'JOIN images i ON i.imageID = t.taskImageID WHERE t.taskID = ? FOR UPDATE'
                );
                if (false === $query || !$query->execute([$taskID])) {
                    throw new \RuntimeException('Could not read the capture OS admission.');
                }
                $row = $query->fetch(\PDO::FETCH_ASSOC);
                $query->closeCursor();
                if (!$row
                    || (int)$row['taskHostID'] !== (int)$task->get('hostID')
                    || (int)$row['taskImageID'] !== $imageID
                    || (int)$row['taskTypeID'] !== (int)$task->get('typeID')
                    || '' !== ReportToken::refusalForHash((string)$row['taskReportTokenHash'], $token)
                ) {
                    return null;
                }
                $configuredOS = (int)$row['imageOSID'];
                $binding = [
                    'boot' => $row['taskReportTokenHash'],
                    'disk' => $disk,
                    'sequence' => $sequence,
                    'auto' => 1 === (int)$row['imageDetectOS'] && $configuredOS === 0,
                    'configuredOS' => $configuredOS,
                ];
                $stored = json_decode((string)$row['taskCaptureOS'], true);
                // A computer that restarts gets a new report token, and the
                // old one stops working. The decision of the earlier boot
                // ends with it, so this boot reports again.
                if (is_array($stored) && $row['taskReportTokenHash'] !== ($stored['boot'] ?? null)) {
                    $stored = null;
                }
                // An edit of the image does not stop a capture that waits or
                // runs: the operating system that a person picks stays at the
                // checkout. But a capture that did not start yet, of an image
                // with none, needs a decision that found one.
                if (is_array($stored) && $binding['auto']
                    && true !== ($stored['auto'] ?? false) && true !== ($stored['admitted'] ?? false)
                ) {
                    $stored = null;
                }
                if (is_array($stored)) {
                    unset($binding['auto'], $binding['configuredOS']);
                    foreach ($binding as $key => $value) {
                        if ($value !== ($stored[$key] ?? null)) {
                            return null;
                        }
                    }
                    if (null !== $manualOS) {
                        if (!$menuCapture || !($stored['fallback'] ?? false)
                            || ($stored['osID'] !== 0 && $stored['osID'] !== $manualOS)
                            || $manualOS < 1 || !(new OS($manualOS))->isValid()
                        ) {
                            return null;
                        }
                        if ($stored['osID'] === 0) {
                            $stored['osID'] = $manualOS;
                            self::saveReceipt($taskID, $stored);
                        }
                    }
                    if ($admit && $stored['osID'] === 0) {
                        return null;
                    }
                    if ($admit && true !== ($stored['admitted'] ?? false)) {
                        $stored['admitted'] = true;
                        self::saveReceipt($taskID, $stored);
                    }
                    return $stored;
                }
                if (null === $document || null !== $manualOS) {
                    return null;
                }
                $choice = CaptureOS::choice($document, $disk);
                if (null !== $choice) {
                    $native = new OS($choice['osID']);
                    if (!$native->isValid() || $choice['family'] !== $native->get('family')) {
                        $choice = null;
                    }
                }
                $osID = $binding['auto'] ? ($choice['osID'] ?? 0) : $binding['configuredOS'];
                $fallback = $menuCapture && $binding['auto'] && $osID === 0 && CaptureOS::unresolved($document, $disk);
                if (($osID < 1 && !$fallback) || (!$menuCapture && 1 === (int)$row['imageDetectOS'] && null === $choice)) {
                    return null;
                }
                $receipt = $binding + ['osID' => $osID, 'detected' => $choice, 'admitted' => false];
                if ($fallback) {
                    $receipt['fallback'] = true;
                }
                self::saveReceipt($taskID, $receipt);
                return $receipt;
            }
        );
    }

    /**
     * Whether the running boot of a task started its capture with a decision.
     * Its checkout must then prove the disk, also when it does not say that it
     * has one. The decision of an earlier boot does not count, and neither
     * does one whose answer never reached FOS.
     */
    public static function isBound(int $taskID): bool
    {
        $query = self::$DB->link()->prepare('SELECT taskCaptureOS, taskReportTokenHash FROM tasks WHERE taskID = ?');
        if (false === $query || !$query->execute([$taskID])) {
            throw new \RuntimeException('Could not read the capture OS admission.');
        }
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        $query->closeCursor();
        $stored = $row ? json_decode((string)$row['taskCaptureOS'], true) : null;
        return is_array($stored) && true === ($stored['admitted'] ?? false) && '' !== (string)$row['taskReportTokenHash']
            && $row['taskReportTokenHash'] === ($stored['boot'] ?? null);
    }

    private static function saveReceipt(int $taskID, array $receipt): void
    {
        $update = self::$DB->link()->prepare('UPDATE tasks SET taskCaptureOS = ? WHERE taskID = ?');
        if (false === $update || !$update->execute([json_encode($receipt, JSON_THROW_ON_ERROR), $taskID])) {
            throw new \RuntimeException('Could not record the capture OS admission.');
        }
    }
}
