<?php
/**
 * The metric list and the text that GET /api/v1/system/metrics sends.
 *
 * PHP version 7.4+
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;

/**
 * The metric list and the text that GET /api/v1/system/metrics sends.
 *
 * ADR 0067. FAMILIES is the whole list: a metric or a label that is not in it
 * cannot be sent. No label may hold a host name, a MAC, an IP address, a user
 * name, a token or a path with an ID, because a metrics store is copied, kept
 * for a long time and read by many people.
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class Metrics extends FOGBase
{
    /**
     * The scope a token must name itself to read the metrics.
     *
     * @var string
     */
    const SCOPE = 'system.metrics.view';
    /**
     * The Prometheus text format, the default.
     *
     * @var string
     */
    const TYPE_TEXT = 'text/plain; version=0.0.4; charset=utf-8';
    /**
     * The OpenMetrics text format, when the Accept header prefers it.
     *
     * @var string
     */
    const TYPE_OPENMETRICS = 'application/openmetrics-text; version=1.0.0; charset=utf-8';
    /**
     * Every metric family: name => type, help and the labels it may carry.
     *
     * The help is not translated: it is part of a machine format, and it must
     * not change with the language of the caller.
     *
     * @var array
     */
    const FAMILIES = [
        'fog_build_info' => [
            'type' => 'gauge',
            'help' => 'The FOG version, the schema and the PHP version. The value is always 1.',
            'labels' => ['version', 'schema', 'schema_steps', 'php_version']
        ],
        'fog_tasks_active' => [
            'type' => 'gauge',
            'help' => 'Tasks that are not finished: queued, checked in or in progress.',
            'labels' => ['state', 'type']
        ],
        'fog_multicast_sessions_active' => [
            'type' => 'gauge',
            'help' => 'Multicast sessions that are not finished.',
            'labels' => []
        ],
        'fog_storage_nodes' => [
            'type' => 'gauge',
            'help' => 'Storage nodes that are up, down or disabled.',
            'labels' => ['state']
        ],
        'fog_storage_group_free_bytes' => [
            'type' => 'gauge',
            'help' => 'The least free space of the nodes of a storage group that reported.',
            'labels' => ['storage_group_id']
        ],
        'fog_agents_checked_in' => [
            'type' => 'gauge',
            'help' => 'Hosts with an agent that checked in within the window.',
            'labels' => ['window_minutes']
        ],
        'fog_webhook_deliveries' => [
            'type' => 'gauge',
            'help' => 'Webhook deliveries that are pending or dead.',
            'labels' => ['state']
        ],
        'fog_webhook_endpoints_paused' => [
            'type' => 'gauge',
            'help' => 'Webhook endpoints that are paused.',
            'labels' => []
        ],
        'fog_api_rate_limited_requests' => [
            'type' => 'gauge',
            'help' => 'API requests over the rate limit in the current minute.',
            'labels' => []
        ],
        'fog_api_failed_sign_ins' => [
            'type' => 'gauge',
            'help' => 'Failed API sign-ins in the current failure window.',
            'labels' => []
        ],
        'fog_http_metrics_available' => [
            'type' => 'gauge',
            'help' => 'Is 1 when API requests are counted. Is 0 when APCu is off: '
                . 'fog_http_requests_total and fog_http_request_duration_seconds are then absent.',
            'labels' => []
        ],
        'fog_http_requests_total' => [
            'type' => 'counter',
            'help' => 'API requests that this web server answered.',
            'labels' => ['route', 'method', 'status_class']
        ],
        'fog_http_request_duration_seconds' => [
            'type' => 'histogram',
            'help' => 'The time to answer an API request.',
            'labels' => ['route', 'method', 'status_class', 'le']
        ],
        'fog_scrape_family_success' => [
            'type' => 'gauge',
            'help' => 'Is 1 when the metric family was counted, and 0 when it is left out.',
            'labels' => ['family']
        ]
    ];
    /**
     * How long a result is kept, in seconds.
     *
     * @var int
     */
    const KEEP = 5;
    /**
     * How long a scrape waits for another one that is counting, in seconds.
     *
     * One second more than MetricsCounts::NODE_SECONDS: a scrape whose nodes
     * all hang is done by then, so the one that waits uses its result.
     *
     * @var int
     */
    const WAIT = 4;
    /**
     * The deadline of a scrape, in seconds. It holds the wait, the queries
     * and the nodes.
     *
     * @var int
     */
    const SCRAPE_SECONDS = 8;
    /**
     * The samples of every family, counted now or up to KEEP seconds ago.
     *
     * The samples are kept and not the text, so one result serves both
     * formats. The caller has checked the token before.
     *
     * The request metrics are not kept: they need no query, and a kept
     * counter can go back. A slow scrape that read it early can write its
     * result after a fast one that read it late, and a counter that goes back
     * looks like a restart to Prometheus.
     *
     * @return array Family name => list of [labels, value].
     */
    public static function collect()
    {
        $end = hrtime(true) / 1e9 + self::SCRAPE_SECONDS;
        $samples = MetricsCache::remember('scrape', self::KEEP, self::WAIT, static function () use ($end) {
            return self::count($end - hrtime(true) / 1e9);
        });
        $success = ['fog_http_metrics_available' => 1];
        $counted = HttpMetrics::available();
        $samples['fog_http_metrics_available'] = [[[], $counted ? 1 : 0]];
        if ($counted) {
            $success += ['fog_http_requests_total' => 0, 'fog_http_request_duration_seconds' => 0];
            try {
                foreach (HttpMetrics::samples() as $family => $list) {
                    $samples[$family] = $list;
                    $success[$family] = 1;
                }
            } catch (\Throwable $e) {
                Problem::logInternal($e, 'metrics of requests');
            }
        }
        foreach ($success as $family => $value) {
            $samples['fog_scrape_family_success'][] = [['family' => $family], $value];
        }
        return $samples;
    }
    /**
     * Counts every family, except those of the requests.
     *
     * A family that fails, or that has too little time left, is left out and
     * its fog_scrape_family_success is 0: a 0 that means "could not count"
     * would be a false value (ADR D9).
     *
     * @param float $seconds The deadline, from now.
     *
     * @return array Family name => list of [labels, value].
     */
    public static function count($seconds)
    {
        $end = hrtime(true) / 1e9 + $seconds;
        $samples = [];
        $failed = [];
        $families = MetricsCounts::families($end);
        try {
            MetricsCounts::limited(static function (callable $limit) use ($families, $end, &$samples, &$failed) {
                foreach ($families as $family => $count) {
                    $left = $end - hrtime(true) / 1e9;
                    if ($left < MetricsCounts::MIN_SECONDS) {
                        break;
                    }
                    $limit($left);
                    try {
                        $samples[$family] = $count();
                    } catch (\Throwable $e) {
                        $failed[$family] = $e;
                    }
                }
            });
        } catch (\Throwable $e) {
            // The time limit could not be set, so nothing was counted, or it
            // could not be put back.
            $failed['time limit'] = $e;
        }
        foreach ($failed as $what => $e) {
            Problem::logInternal($e, 'metrics ' . $what);
        }
        $success = [];
        // In the order of the text, not in the order they were counted.
        foreach (array_keys(array_intersect_key(self::FAMILIES, $families)) as $family) {
            $success[] = [['family' => $family], isset($samples[$family]) ? 1 : 0];
        }
        $samples['fog_scrape_family_success'] = $success;
        return $samples;
    }
    /**
     * Does the Accept header ask for OpenMetrics?
     *
     * Only when it gives OpenMetrics 1.0 a higher q than the text format.
     * No header and a bare wildcard give both the same q, so they do not.
     *
     * @param string|null $accept The Accept header.
     *
     * @return bool
     */
    public static function wantsOpenMetrics($accept)
    {
        return self::_quality($accept, 'application', 'openmetrics-text', '1.0.0')
            > self::_quality($accept, 'text', 'plain', '0.0.4');
    }
    /**
     * The q that an Accept header gives one media type (RFC 9110 12.5.1).
     *
     * The most specific range that matches decides. A range that names
     * another version of the format is not a match.
     *
     * @param string|null $accept  The Accept header.
     * @param string      $type    The type, such as text.
     * @param string      $subtype The subtype, such as plain.
     * @param string      $version The version FOG sends.
     *
     * @return float 0 when nothing matches.
     */
    private static function _quality($accept, $type, $subtype, $version)
    {
        $rank = [
            '*/*' => 1,
            $type . '/*' => 2,
            $type . '/' . $subtype => 3
        ];
        $best = 0;
        $quality = 0.0;
        foreach (explode(',', strtolower((string)$accept)) as $range) {
            $params = array_map('trim', explode(';', $range));
            $specific = $rank[array_shift($params)] ?? 0;
            $q = 1.0;
            foreach ($params as $param) {
                list($name, $value) = array_map('trim', explode('=', $param, 2)) + ['', ''];
                $value = trim($value, '"');
                if ('q' === $name) {
                    $q = is_numeric($value) ? min(1.0, max(0.0, (float)$value)) : 0.0;
                } elseif ('version' === $name && 3 === $specific) {
                    $specific = $version === $value ? 4 : 0;
                }
            }
            if ($specific > $best) {
                $best = $specific;
                $quality = $q;
            } elseif ($specific > 0 && $specific === $best) {
                $quality = max($quality, $q);
            }
        }
        return $quality;
    }
    /**
     * Writes the samples as text.
     *
     * The families go out in the order of FAMILIES, so the samples of one
     * family are together, as both formats require.
     *
     * A histogram sample has the value ['buckets' => [[bound, count], ...],
     * 'sum' => number, 'count' => number]. Each bucket count includes the
     * buckets below it. The +Inf bucket is written here, from the count.
     *
     * @param array $samples     Family name => list of [labels, value].
     * @param bool  $openMetrics True for OpenMetrics 1.0, else 0.0.4.
     *
     * @throws \LogicException On a metric or a label that is not in FAMILIES.
     *
     * @return string
     */
    public static function render(array $samples, $openMetrics = false)
    {
        $unknown = array_diff_key($samples, self::FAMILIES);
        if (count($unknown) > 0) {
            throw new \LogicException(
                'Unknown metric: ' . implode(', ', array_keys($unknown))
            );
        }
        $out = '';
        foreach (self::FAMILIES as $family => $about) {
            if (!isset($samples[$family])) {
                continue;
            }
            // OpenMetrics names a counter family without its _total suffix.
            $title = $openMetrics && 'counter' === $about['type']
                ? substr($family, 0, -strlen('_total'))
                : $family;
            $help = ['\\' => '\\\\', "\n" => '\\n'] + ($openMetrics ? ['"' => '\\"'] : []);
            $out .= '# HELP ' . $title . ' ' . strtr($about['help'], $help) . "\n"
                . '# TYPE ' . $title . ' ' . $about['type'] . "\n";
            foreach ($samples[$family] as list($labels, $value)) {
                $extra = array_diff(array_keys($labels), $about['labels']);
                if (count($extra) > 0) {
                    throw new \LogicException(
                        'Label not allowed on ' . $family . ': ' . implode(', ', $extra)
                    );
                }
                if ('histogram' !== $about['type']) {
                    $out .= self::_line($family, $labels, $value);
                    continue;
                }
                foreach ($value['buckets'] as list($bound, $count)) {
                    $out .= self::_line(
                        $family . '_bucket',
                        $labels + ['le' => self::_number((float)$bound, true)],
                        $count
                    );
                }
                $out .= self::_line($family . '_bucket', $labels + ['le' => '+Inf'], $value['count'])
                    . self::_line($family . '_sum', $labels, $value['sum'])
                    . self::_line($family . '_count', $labels, $value['count']);
            }
        }
        return $out . ($openMetrics ? "# EOF\n" : '');
    }
    /**
     * One sample line.
     *
     * @param string    $name   The sample name.
     * @param array     $labels Label name => value.
     * @param int|float $value  The value.
     *
     * @return string
     */
    private static function _line($name, array $labels, $value)
    {
        $pairs = [];
        foreach ($labels as $label => $text) {
            $pairs[] = $label . '="' . strtr(
                (string)$text,
                ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n']
            ) . '"';
        }
        return $name
            . (count($pairs) > 0 ? '{' . implode(',', $pairs) . '}' : '')
            . ' ' . self::_number($value) . "\n";
    }
    /**
     * A number as both formats spell it.
     *
     * json_encode() and not a string cast: before PHP 8 a cast writes the
     * decimal comma of the locale.
     *
     * @param int|float $value The number.
     * @param bool      $point True to keep the ".0" of a whole float.
     *
     * @return string
     */
    private static function _number($value, $point = false)
    {
        if (is_float($value) && !is_finite($value)) {
            return is_nan($value) ? 'NaN' : ($value > 0 ? '+Inf' : '-Inf');
        }
        return (string)json_encode($value, $point ? JSON_PRESERVE_ZERO_FRACTION : 0);
    }
}
