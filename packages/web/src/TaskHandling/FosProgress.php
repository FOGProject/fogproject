<?php
/**
 * Imaging progress that FOS posts as numbers, to POST /fos/v1/task/progress.
 *
 * PHP version 7.4+
 *
 * @category FosProgress
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\Task;

/**
 * Checks and stores one progress report.
 *
 * service/progress.php takes the same report as one line of text that
 * partclone formatted: "108.53MB/min@00:01:23@...", so the server cleans
 * strings it did not write. Here FOS sends numbers and the server writes the
 * text the task list shows, with the code that already formats a rate and a
 * size. The stored columns are the same, so every page that reads them is
 * unchanged.
 *
 * @category FosProgress
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosProgress extends FOGBase
{
    /**
     * The largest byte count accepted: 1 PiB. Above any disk FOS images, and
     * well inside a 64-bit integer and the precision of a float.
     */
    const MAX_BYTES = 1125899906842624;
    /**
     * The largest second count accepted: 30 days.
     */
    const MAX_SECONDS = 2592000;
    /**
     * The link speed range, in Mb/s, that progress.php accepts too (#2391).
     */
    const MAX_LINK_MBPS = 400000;

    /**
     * The report in a body, checked.
     *
     * Required: bytes_done, bytes_total, rate_bps, elapsed_s, remaining_s,
     * each a non-negative integer, with bytes_done no more than bytes_total.
     * Optional: percent (0 to 100, else it is worked out from the bytes),
     * link_mbps (1 to 400000) and partition_bytes (the size of the partition
     * a capture reads, recorded in the image). A JSON number that is a whole
     * float, such as 12.0, counts as an integer.
     *
     * @param array $body the decoded JSON body
     *
     * @return array|string the report, or the reason it was refused
     */
    public static function parse(array $body)
    {
        $limits = [
            'bytes_done' => self::MAX_BYTES,
            'bytes_total' => self::MAX_BYTES,
            'rate_bps' => self::MAX_BYTES,
            'elapsed_s' => self::MAX_SECONDS,
            'remaining_s' => self::MAX_SECONDS,
        ];
        $report = [];
        foreach ($limits as $key => $max) {
            $value = self::_int($body[$key] ?? null, 0, $max);
            if (null === $value) {
                return sprintf('%s must be an integer from 0 to %d', $key, $max);
            }
            $report[$key] = $value;
        }
        if ($report['bytes_done'] > $report['bytes_total']) {
            return 'bytes_done must not be more than bytes_total';
        }
        if (array_key_exists('percent', $body)) {
            $percent = $body['percent'];
            if ((!is_int($percent) && !is_float($percent))
                || $percent < 0
                || $percent > 100
            ) {
                return 'percent must be a number from 0 to 100';
            }
            $report['percent'] = (float)$percent;
        } else {
            $report['percent'] = $report['bytes_total'] > 0
                ? 100 * $report['bytes_done'] / $report['bytes_total']
                : 0.0;
        }
        foreach ([
            'link_mbps' => [1, self::MAX_LINK_MBPS],
            'partition_bytes' => [1, self::MAX_BYTES],
        ] as $key => $range) {
            if (!array_key_exists($key, $body)) {
                $report[$key] = null;
                continue;
            }
            $value = self::_int($body[$key], $range[0], $range[1]);
            if (null === $value) {
                return sprintf(
                    '%s must be an integer from %d to %d',
                    $key,
                    $range[0],
                    $range[1]
                );
            }
            $report[$key] = $value;
        }
        return $report;
    }
    /**
     * Stores a report parse() accepted on the task, and on a capture adds
     * the partition size to the image, as progress.php does.
     *
     * @param Task  $Task   the host's imaging task
     * @param array $report what parse() returned
     *
     * @return void
     */
    public static function apply(Task $Task, array $report): void
    {
        $percent = round($report['percent'], 2);
        $Task->set('bpm', Task::formatRate($report['rate_bps'] * 60.0))
            ->set('timeElapsed', self::clock($report['elapsed_s']))
            ->set('timeRemaining', self::clock($report['remaining_s']))
            ->set('dataCopied', self::formatByteSize($report['bytes_done']))
            ->set('dataTotal', self::formatByteSize($report['bytes_total']))
            ->set('percent', $percent)
            ->set('pct', $percent);
        if (null !== $report['link_mbps']) {
            $Task->set('linkMbps', $report['link_mbps']);
        }
        $Task->save();
        if (null === $report['partition_bytes'] || !$Task->isCapture()) {
            return;
        }
        // Read again, so the save below writes only this column: the image that
        // came with the task would write its whole old row (#3806).
        $Image = new Image((int)$Task->getImage()->get('id'));
        if (!$Image->wasFound()) {
            return;
        }
        $size = (string)$report['partition_bytes'];
        $parts = array_filter(
            explode(':', trim((string)$Image->get('size'))),
            function (string $part): bool {
                return '' !== $part;
            }
        );
        if (in_array($size, $parts, true)) {
            return;
        }
        $parts[] = $size;
        $Image->set('size', implode(':', $parts) . ':')->save();
    }
    /**
     * Seconds as HH:MM:SS, the form partclone writes.
     *
     * @param int $seconds the seconds
     *
     * @return string
     */
    public static function clock(int $seconds): string
    {
        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );
    }
    /**
     * A JSON integer in a range, or null.
     *
     * @param mixed $value the decoded value
     * @param int   $min   the least accepted
     * @param int   $max   the most accepted
     *
     * @return ?int
     */
    private static function _int($value, int $min, int $max): ?int
    {
        // Range first: a float past PHP_INT_MAX casts to 0, not an error.
        if (is_float($value) && floor($value) === $value
            && $value >= $min && $value <= $max
        ) {
            $value = (int)$value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            return null;
        }
        return $value;
    }
}
