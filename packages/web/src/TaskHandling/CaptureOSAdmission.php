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
        bool $admit = false
    ): ?array {
        if (!$task->isCapture() || !preg_match('~\A/dev/[a-zA-Z0-9._-]+\z~D', $disk)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $sequence)
        ) {
            return null;
        }
        $taskID = (int)$task->get('id');
        $imageID = (int)$image->get('id');
        return self::$DB->retryTransaction(
            static function () use ($task, $taskID, $imageID, $token, $disk, $sequence, $document, $admit): ?array {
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
                $binding = [
                    'boot' => $row['taskReportTokenHash'],
                    'disk' => $disk,
                    'sequence' => $sequence,
                    'auto' => 1 === (int)$row['imageDetectOS'] && (int)$row['imageOSID'] === 0,
                    'configuredOS' => (int)$row['imageOSID'],
                ];
                $stored = json_decode((string)$row['taskCaptureOS'], true);
                // A computer that restarts gets a new report token, and the
                // old one stops working. The decision of the earlier boot
                // ends with it, so this boot reports again.
                if (is_array($stored) && $row['taskReportTokenHash'] !== ($stored['boot'] ?? null)) {
                    $stored = null;
                }
                // Until the capture starts, a change of the image needs a
                // new decision, and a new report gives it. After the start,
                // the files exist, and an edit of the image must not lose
                // them.
                if (is_array($stored) && true !== ($stored['admitted'] ?? false) && null !== $document
                    && ($binding['auto'] !== ($stored['auto'] ?? null)
                    || $binding['configuredOS'] !== ($stored['configuredOS'] ?? null))
                ) {
                    $stored = null;
                }
                if (is_array($stored)) {
                    if (true === ($stored['admitted'] ?? false)) {
                        unset($binding['auto'], $binding['configuredOS']);
                    }
                    foreach ($binding as $key => $value) {
                        if ($value !== ($stored[$key] ?? null)) {
                            return null;
                        }
                    }
                    if ($admit && true !== ($stored['admitted'] ?? false)) {
                        $stored['admitted'] = true;
                        self::saveReceipt($taskID, $stored);
                    }
                    return $stored;
                }
                if (null === $document) {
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
                if ($osID < 1 || (1 === (int)$row['imageDetectOS'] && null === $choice)) {
                    return null;
                }
                $receipt = $binding + ['osID' => $osID, 'detected' => $choice, 'admitted' => false];
                self::saveReceipt($taskID, $receipt);
                return $receipt;
            }
        );
    }

    /**
     * Whether the running boot of a task has a decision. Its checkout must
     * then prove the disk, also when it does not say that it has one. The
     * decision of an earlier boot does not count.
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
        return is_array($stored) && '' !== (string)$row['taskReportTokenHash']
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
