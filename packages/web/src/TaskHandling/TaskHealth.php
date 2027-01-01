<?php
/**
 * Observes native deployment progress and provides the read-only health assessment.
 */

declare(strict_types=1);

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Items\Task;
use FOG\Managers\TaskManager;
use FOG\Net\ReportToken;

final class TaskHealth extends FOGBase
{
    const LIMIT_SECONDS = 600;

    /**
     * The optional extension on the authenticated FOS progress report.
     *
     * @param mixed $value The transfer object decoded from JSON.
     * @return ?array The validated event or null.
     */
    public static function parse($value): ?array
    {
        if (!is_array($value)
            || !is_string($value['attempt'] ?? null)
            || !preg_match('/\A[0-9a-f]{32}\z/', $value['attempt'])
            || !is_int($value['segment'] ?? null) || $value['segment'] < 1
            || !is_int($value['sequence'] ?? null) || $value['sequence'] < 1
            || !is_bool($value['ended'] ?? null)
        ) {
            return null;
        }
        return $value;
    }

    /**
     * Records an event on the native live task row, under the same lock as
     * checkout, cancellation and admission. No observation changes task state.
     */
    public static function record(Task $task, string $token, array $event, ?array $report, int $receivedAt): void
    {
        self::$DB->retryTransaction(static function () use ($task, $token, $event, $report, $receivedAt): void {
            if (!(new TaskManager())->lockLive($task->get('id'))) {
                return;
            }
            $task->load();
            if ((int)$task->get('stateID') !== (int)self::getProgressState()
                || '' !== ReportToken::refusalForHash((string)$task->get('reportTokenHash'), $token)
            ) {
                return;
            }
            $evidence = self::advance((string)$task->get(Task::HEALTH_EVIDENCE_FIELD), $event, $report, $receivedAt);
            if (null === $evidence) {
                return;
            }
            $task->set(Task::HEALTH_EVIDENCE_FIELD, json_encode($evidence, JSON_THROW_ON_ERROR));
            $saved = null === $report ? $task->save() : FosProgress::apply($task, $report);
            if (!$saved) {
                throw new \PDOException('The transfer observation could not be saved.');
            }
        });
    }

    /**
     * Applies one event to the current attempt, or returns null for an event
     * that cannot update it. An in-order report with unchanged bytes is fresh
     * evidence of contact. A replay or a regressing report is neither.
     */
    public static function advance(string $stored, array $event, ?array $report, int $now): ?array
    {
        $previous = json_decode($stored, true) ?? [];
        $segment = $previous['segment'] ?? 0;
        if (($previous['attempt'] ?? null) !== $event['attempt']
            || $event['segment'] < $segment
            || $event['sequence'] <= ($previous['sequence'] ?? 0)
            || ($event['segment'] === $segment && !empty($previous['ended']))
        ) {
            return null;
        }
        $newSegment = $event['segment'] > $segment;
        $bytes = $newSegment ? 0 : ($previous['bytes'] ?? 0);
        $done = $report['bytes_done'] ?? $bytes;
        if ($done < $bytes) {
            return null;
        }
        $lastProgress = $previous['lastProgress'] ?? null;
        $lastReport = $previous['lastReport'] ?? null;
        if (null !== $report) {
            $lastReport = max($now, $lastReport ?? $now);
            if ($done > $bytes) {
                $lastProgress = $lastReport;
            }
        }
        return [
            'attempt' => $event['attempt'],
            'segment' => $event['segment'],
            'sequence' => $event['sequence'],
            'ended' => $event['ended'],
            'bytes' => $done,
            'lastProgress' => $lastProgress,
            'lastReport' => $lastReport,
        ];
    }

    /**
     * Shared projection for a scoped task row. A positive payload counter in
     * the current segment is the evidence that a transfer actually started.
     */
    public static function assess(string $stored, bool $inProgress, int $now): array
    {
        $evidence = json_decode($stored, true) ?? [];
        $progress = $evidence['lastProgress'] ?? null;
        $report = $evidence['lastReport'] ?? null;
        $age = null !== $progress && $progress <= $now ? $now - $progress : null;
        $active = $inProgress && empty($evidence['ended']) && ($evidence['bytes'] ?? 0) > 0;
        return [
            'lastProgressAt' => null === $progress ? null : gmdate('Y-m-d\TH:i:s\Z', $progress),
            'lastProgressAgeSeconds' => $age,
            'warning' => $active && null !== $age && $age >= self::LIMIT_SECONDS ? 'no_progress' : null,
            'lastProgressReportAt' => null === $report ? null : gmdate('Y-m-d\TH:i:s\Z', $report),
        ];
    }

    /** A translated text label suitable for both task lists. */
    public static function warningText(string $stored, bool $inProgress, int $now): string
    {
        $health = self::assess($stored, $inProgress, $now);
        if (null === $health['warning']) {
            return '';
        }
        $text = sprintf(_('No progress for %d min'), intdiv($health['lastProgressAgeSeconds'], 60));
        $report = $health['lastProgressReportAt'];
        $reportedAt = null === $report ? false : strtotime($report);
        if (false !== $reportedAt && $now - $reportedAt >= self::LIMIT_SECONDS) {
            $text .= '. ' . sprintf(_('No report since %s'), gmdate('Y-m-d H:i:s', $reportedAt) . ' UTC');
        }
        return $text;
    }
}
