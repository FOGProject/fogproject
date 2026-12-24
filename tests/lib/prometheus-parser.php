<?php
/**
 * A strict parser of the Prometheus text format 0.0.4 and OpenMetrics 1.0.
 *
 * Written from the two format specifications, not from FOG\Router\Metrics, so
 * a fault in the renderer does not pass here. It reads what FOG may send
 * and refuses the rest: no timestamp and no exemplar.
 *
 *  - https://prometheus.io/docs/instrumenting/exposition_formats/
 *  - https://prometheus.io/docs/specs/om/open_metrics_spec/
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Parses one exposition.
 *
 * @param string $text        The body.
 * @param bool   $openMetrics True for OpenMetrics 1.0, else 0.0.4.
 *
 * @throws \RuntimeException On the first line that breaks a rule.
 *
 * @return array Family => ['type' =>, 'help' =>, 'samples' => list of
 *               ['name' =>, 'labels' =>, 'value' => float]].
 */
function prometheusParse($text, $openMetrics)
{
    if ('' === $text || "\n" !== substr($text, -1)) {
        throw new \RuntimeException('the last line does not end with a line feed');
    }
    if (1 !== preg_match('//u', $text) || false !== strpos($text, "\r")) {
        throw new \RuntimeException('the text is not UTF-8 with line feeds only');
    }
    $lines = explode("\n", substr($text, 0, -1));
    if ($openMetrics) {
        if ('# EOF' !== array_pop($lines)) {
            throw new \RuntimeException('OpenMetrics does not end with # EOF');
        }
    }
    $families = [];
    $series = [];
    $current = null;
    foreach ($lines as $i => $line) {
        $at = 'line ' . ($i + 1) . ' (' . $line . '): ';
        if ('' === $line) {
            throw new \RuntimeException($at . 'an empty line');
        }
        if ('#' === $line[0]) {
            if (1 !== preg_match('/^# (HELP|TYPE) ([a-zA-Z_:][a-zA-Z0-9_:]*) (.+)$/D', $line, $m)) {
                throw new \RuntimeException($at . 'a comment that is not HELP or TYPE');
            }
            list(, $kind, $name, $rest) = $m;
            if ($name !== $current) {
                if (isset($families[$name])) {
                    throw new \RuntimeException($at . 'the family is not in one block');
                }
                $current = $name;
                $families[$name] = ['type' => null, 'help' => null, 'samples' => []];
            }
            $key = strtolower($kind);
            if (null !== $families[$name][$key]) {
                throw new \RuntimeException($at . 'a second ' . $kind);
            }
            if (count($families[$name]['samples']) > 0) {
                throw new \RuntimeException($at . $kind . ' after a sample');
            }
            if ('TYPE' === $kind) {
                $types = $openMetrics
                    ? ['gauge', 'counter', 'histogram', 'gaugehistogram', 'stateset', 'info', 'summary', 'unknown']
                    : ['gauge', 'counter', 'histogram', 'summary', 'untyped'];
                if (!in_array($rest, $types, true)) {
                    throw new \RuntimeException($at . 'an unknown type');
                }
                if ($openMetrics && 'counter' === $rest && '_total' === substr($name, -6)) {
                    throw new \RuntimeException($at . 'an OpenMetrics counter family named _total');
                }
            } else {
                $rest = prometheusUnescape($rest, $openMetrics, $at);
            }
            $families[$name][$key] = $rest;
            continue;
        }
        $sample = prometheusSample($line, $openMetrics, $at);
        if (null === $current || null === $families[$current]['type']) {
            throw new \RuntimeException($at . 'a sample with no TYPE before it');
        }
        $suffixes = [
            'counter' => $openMetrics ? ['_total'] : [''],
            'histogram' => ['_bucket', '_sum', '_count'],
        ][$families[$current]['type']] ?? [''];
        $names = array_map(static function ($suffix) use ($current) {
            return $current . $suffix;
        }, $suffixes);
        if (!in_array($sample['name'], $names, true)) {
            throw new \RuntimeException($at . 'the sample is not of the family ' . $current);
        }
        $labels = $sample['labels'];
        ksort($labels);
        $id = $sample['name'] . json_encode($labels);
        if (isset($series[$id])) {
            throw new \RuntimeException($at . 'a duplicate series');
        }
        $series[$id] = true;
        if ('counter' === $families[$current]['type'] && !($sample['value'] >= 0)) {
            throw new \RuntimeException($at . 'a counter below 0');
        }
        $families[$current]['samples'][] = $sample;
    }
    foreach ($families as $name => $family) {
        if (null === $family['type']) {
            throw new \RuntimeException($name . ': no TYPE');
        }
        if ('histogram' === $family['type']) {
            prometheusCheckHistogram($name, $family['samples'], $openMetrics);
        }
    }

    return $families;
}

/**
 * Parses one sample line: name, labels and value.
 *
 * @param string $line        The line.
 * @param bool   $openMetrics True for OpenMetrics 1.0, which has no comma
 *                            after the last label. 0.0.4 allows one.
 * @param string $at          Where it is, for the message.
 *
 * @throws \RuntimeException When the line breaks a rule.
 *
 * @return array name, labels, value
 */
function prometheusSample($line, $openMetrics, $at)
{
    if (1 !== preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*)/', $line, $m)) {
        throw new \RuntimeException($at . 'no valid metric name');
    }
    $name = $m[1];
    $rest = substr($line, strlen($name));
    $labels = [];
    if ('{' === substr($rest, 0, 1)) {
        $rest = substr($rest, 1);
        while (1 === preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)="((?:[^"\\\\]|\\\\.)*)"(,|(?=\}))/', $rest, $m)) {
            if (0 === strpos($m[1], '__')) {
                throw new \RuntimeException($at . 'a reserved label name');
            }
            if (array_key_exists($m[1], $labels)) {
                throw new \RuntimeException($at . 'a label twice');
            }
            $labels[$m[1]] = prometheusUnescape($m[2], true, $at);
            $rest = substr($rest, strlen($m[0]));
            if ($openMetrics && ',' === $m[3] && '}' === substr($rest, 0, 1)) {
                throw new \RuntimeException($at . 'a comma after the last label');
            }
        }
        if ('}' !== substr($rest, 0, 1)) {
            throw new \RuntimeException($at . 'a malformed label set');
        }
        $rest = substr($rest, 1);
    }
    if (1 !== preg_match('/^ ([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?|[+-]Inf|NaN)$/D', $rest, $m)) {
        throw new \RuntimeException($at . 'the value is not a number');
    }

    return ['name' => $name, 'labels' => $labels, 'value' => prometheusNumber($m[1])];
}

/**
 * Reads a number, +Inf, -Inf or NaN.
 *
 * @param string $text The text.
 *
 * @return float
 */
function prometheusNumber($text)
{
    $special = ['+Inf' => INF, '-Inf' => -INF, 'NaN' => NAN];

    return $special[$text] ?? (float)$text;
}

/**
 * Undoes the escapes of a HELP text or a label value.
 *
 * @param string $text  The text as sent.
 * @param bool   $quote Whether \" is an escape here.
 * @param string $at    Where it is, for the message.
 *
 * @throws \RuntimeException On an escape the format does not have.
 *
 * @return string
 */
function prometheusUnescape($text, $quote, $at)
{
    return preg_replace_callback(
        '/\\\\(.?)/s',
        static function ($m) use ($quote, $at) {
            $map = ['\\' => '\\', 'n' => "\n"] + ($quote ? ['"' => '"'] : []);
            if (!isset($map[$m[1]])) {
                throw new \RuntimeException($at . 'an escape that is not in the format');
            }

            return $map[$m[1]];
        },
        $text
    );
}

/**
 * The rules of a histogram, for each label set without `le`.
 *
 * The bounds rise, the buckets never fall, the last one is +Inf and is equal
 * to _count, and _sum and _count are there once.
 *
 * @param string $family      The family.
 * @param array  $samples     Its samples.
 * @param bool   $openMetrics True for OpenMetrics 1.0: a bound is a float.
 *
 * @throws \RuntimeException When a rule is broken.
 *
 * @return void
 */
function prometheusCheckHistogram($family, array $samples, $openMetrics)
{
    $sets = [];
    foreach ($samples as $sample) {
        $labels = $sample['labels'];
        $le = $labels['le'] ?? null;
        unset($labels['le']);
        ksort($labels);
        $set = json_encode($labels);
        $part = substr($sample['name'], strlen($family) + 1);
        if (('bucket' === $part) !== (null !== $le)) {
            throw new \RuntimeException($family . ': le belongs on a bucket and only there');
        }
        if (null !== $le) {
            if ($openMetrics && 1 !== preg_match('/^(\+Inf|[0-9.]*\.[0-9]+|[0-9.]+e[+-]?[0-9]+)$/D', $le)) {
                throw new \RuntimeException($family . ': the bound ' . $le . ' is not written as a float');
            }
            $sets[$set]['bucket'][] = [prometheusNumber($le), $sample['value']];
            continue;
        }
        $sets[$set][$part] = $sample['value'];
    }
    foreach ($sets as $set => $parts) {
        if (!isset($parts['bucket'], $parts['sum'], $parts['count'])) {
            throw new \RuntimeException($family . $set . ': a part is missing');
        }
        $last = [-INF, 0.0];
        foreach ($parts['bucket'] as $bucket) {
            if ($bucket[0] <= $last[0] || $bucket[1] < $last[1]) {
                throw new \RuntimeException($family . $set . ': a bound or a bucket falls');
            }
            $last = $bucket;
        }
        if (INF !== $last[0] || $last[1] !== $parts['count']) {
            throw new \RuntimeException($family . $set . ': the +Inf bucket is not the count');
        }
    }
}
