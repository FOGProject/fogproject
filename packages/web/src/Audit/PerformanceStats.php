<?php
/**
 * Which computers are slower than others of the same model.
 *
 * PHP version 7.4+
 *
 * @category PerformanceStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Router\Route;

/**
 * Which computers are slower than others of the same model (#4090).
 *
 * The input is the newest Performance Test run of each host in the window.
 * The reference is the MEDIAN of the model, not the average: one broken disk
 * must not move it. Only hosts the user may see count, in the medians too.
 *
 * @category PerformanceStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PerformanceStats extends WindowedStats
{
    /**
     * The hosts a set needs before it has a median.
     *
     * @var int
     */
    const MIN_HOSTS = 3;
    /**
     * A host below this percentage of the median is slow.
     *
     * @var int
     */
    const SLOW_PERCENT = 75;

    /**
     * The newest run of each host in the window.
     *
     * The newest runs come first, so a capped read keeps them.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _runsSql()
    {
        return "SELECT `hosts`.`hostID` AS `hostID`,
                       `hosts`.`hostName` AS `hostName`,
                       `hosts`.`hostHardwareModelID` AS `modelID`,
                       `hardwareModels`.`hwmName` AS `modelName`,
                       `inventory`.`iSysman` AS `sysman`,
                       `inventory`.`iSysproduct` AS `sysproduct`,
                       `r`.`hptDateTime` AS `date`,
                       `r`.`hptDiskMBps` AS `disk`,
                       `r`.`hptNetMBps` AS `network`,
                       `r`.`hptCpuMBps` AS `cpu`,
                       `r`.`hptRatio` AS `ratio`,
                       `r`.`hptFormat` AS `format`,
                       `r`.`hptSample` AS `sample`,
                       `r`.`hptBottleneck` AS `bottleneck`
                  FROM (SELECT `hostPerfTests`.*,
                               ROW_NUMBER() OVER (
                                   PARTITION BY `hptHostID`
                                   ORDER BY `hptDateTime` DESC, `hptID` DESC
                               ) AS `newest`
                          FROM `hostPerfTests`
                         WHERE `hptDateTime` BETWEEN :start AND :end) AS `r`
                 INNER JOIN `hosts`
                         ON `hosts`.`hostID` = `r`.`hptHostID`
                  LEFT OUTER JOIN `hardwareModels`
                         ON `hardwareModels`.`hwmID` = `hosts`.`hostHardwareModelID`
                  LEFT OUTER JOIN `inventory`
                         ON `inventory`.`iHostID` = `hosts`.`hostID`
                 WHERE `r`.`newest` = 1" . Route::visibleSql('host') . "
                 ORDER BY `r`.`hptDateTime` DESC, `r`.`hptID` DESC
                 LIMIT " . (self::MAX_ROWS + 1);
    }

    /**
     * One result of a host the user may see, from any time.
     *
     * @return string
     */
    private static function _anySql()
    {
        return "SELECT `hostPerfTests`.`hptID` AS `id`
                  FROM `hostPerfTests`
                 INNER JOIN `hosts`
                         ON `hosts`.`hostID` = `hostPerfTests`.`hptHostID`"
            . Route::visibleSql('host', 'WHERE') . "
                 LIMIT 1";
    }

    /**
     * The comparison for a window.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array what compare() returns, and 'truncated'
     */
    public static function report(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        // A failed read answers false, which readWindow() casts to [false].
        $rows = array_filter(
            self::readWindow(self::_runsSql(), $start, $end),
            'is_array'
        );
        $report = self::compare(array_slice($rows, 0, self::MAX_ROWS));
        $report['truncated'] = count($rows) > self::MAX_ROWS;

        return $report;
    }

    /**
     * Whether the user may see any result, in or out of a window.
     *
     * @return bool
     */
    public static function hasResults()
    {
        $row = self::$DB->query(self::_anySql())->fetch()->get();

        return is_array($row) && isset($row['id']);
    }

    /**
     * The key of a model, as the report takes it in its URL.
     *
     * @param int    $modelID the hardware model of the host, 0 for none
     * @param string $sysman  the manufacturer in the inventory
     * @param string $product the product in the inventory
     *
     * @return string '' for an unknown model
     */
    public static function modelKey($modelID, $sysman, $product)
    {
        if ((int)$modelID > 0) {
            return 'id:' . (int)$modelID;
        }
        $sysman = self::_text($sysman);
        $product = self::_text($product);
        if ('' === $sysman || '' === $product) {
            return '';
        }

        return 'inv:' . rtrim(
            strtr(base64_encode($sysman . "\n" . $product), '+/', '-_'),
            '='
        );
    }

    /**
     * The same model label in both Performance Report views.
     *
     * @param string $key Model key, or empty when unknown
     * @param array  $row Model assignment and inventory fields
     *
     * @return string
     */
    public static function modelLabel($key, array $row)
    {
        if ('' === $key) {
            return _('Unknown model');
        }
        if ((int)$row['modelID'] > 0) {
            return (string)$row['modelName'];
        }
        return self::_text($row['sysman']) . ' ' . self::_text($row['sysproduct']);
    }

    /**
     * An inventory string as plain text.
     *
     * The inventory endpoint HTML-escapes what it stores; the fog-agent does
     * not. Decoded here, so both give one model.
     *
     * @param mixed $value the stored string
     *
     * @return string
     */
    private static function _text($value)
    {
        return trim(
            html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
    }

    /**
     * The median of a set, or null for a set that is too small.
     *
     * @param array $values the rates
     *
     * @return float|null
     */
    public static function median(array $values)
    {
        $count = count($values);
        if ($count < self::MIN_HOSTS) {
            return null;
        }
        sort($values);
        $middle = intdiv($count, 2);

        return 1 === $count % 2
            ? (float)$values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * Compares each run with the median of its model.
     *
     * @param array $rows one row for each host, as _runsSql() names them
     *
     * @return array 'tested', 'compared' and 'slow' are counts.
     *               'models' is key => ['label', 'computers', 'slow',
     *               'medians' => stage => list of ['format', 'sample',
     *               'median']].
     *               'computers' is a list of ['hostID', 'hostName', 'model',
     *               'label', 'rates' => stage => float|null, 'noRatio',
     *               'percents' => stage => float|null, 'slow' => stages,
     *               'bottleneck', 'date'], slow computers first.
     */
    public static function compare(array $rows)
    {
        $computers = [];
        $models = [];
        $sets = [];
        foreach ($rows as $row) {
            $key = self::modelKey(
                (int)$row['modelID'],
                (string)$row['sysman'],
                (string)$row['sysproduct']
            );
            $label = self::modelLabel($key, $row);
            // A rate of 0 was not measured. FOS stores the network rate
            // multiplied by the compression ratio (times 100) of the image
            // it read, so it is divided by it to compare two images.
            $ratio = (int)$row['ratio'];
            $rates = [
                'disk' => (int)$row['disk'] > 0 ? (float)$row['disk'] : null,
                'network' => (int)$row['network'] > 0 && $ratio > 0
                    ? (int)$row['network'] * 100 / $ratio
                    : null,
                'cpu' => (int)$row['cpu'] > 0 ? (float)$row['cpu'] : null
            ];
            // The decompression rate depends on the image too, so only runs
            // on the same sample are one set.
            $set = [
                'disk' => '',
                'network' => '',
                'cpu' => $row['format'] . "\n" . $row['sample']
            ];
            if (!isset($models[$key])) {
                $models[$key] = [
                    'label' => $label,
                    'computers' => 0,
                    'slow' => 0,
                    'medians' => ['disk' => [], 'network' => [], 'cpu' => []]
                ];
            }
            $models[$key]['computers']++;
            foreach ($rates as $stage => $rate) {
                if (null !== $rate && '' !== $key) {
                    $sets[$key][$stage][$set[$stage]][] = $rate;
                }
            }
            $computers[] = [
                'hostID' => (int)$row['hostID'],
                'hostName' => (string)$row['hostName'],
                'model' => $key,
                'label' => $label,
                'rates' => $rates,
                'noRatio' => (int)$row['network'] > 0 && $ratio < 1,
                'set' => $set,
                'percents' => [],
                'slow' => [],
                'bottleneck' => (string)$row['bottleneck'],
                'date' => (string)$row['date']
            ];
        }

        $medians = [];
        foreach ($sets as $key => $stages) {
            foreach ($stages as $stage => $groups) {
                foreach ($groups as $name => $values) {
                    $median = self::median($values);
                    if (null === $median) {
                        continue;
                    }
                    $medians[$key][$stage][$name] = $median;
                    [$format, $sample] = explode("\n", $name . "\n", 3);
                    $models[$key]['medians'][$stage][] = [
                        'format' => $format,
                        'sample' => $sample,
                        'median' => $median
                    ];
                }
            }
        }

        $slow = 0;
        foreach ($computers as &$computer) {
            $key = $computer['model'];
            foreach ($computer['rates'] as $stage => $rate) {
                $median = $medians[$key][$stage][$computer['set'][$stage]]
                    ?? null;
                if (null === $rate || null === $median) {
                    $computer['percents'][$stage] = null;
                    continue;
                }
                $computer['percents'][$stage] = $rate * 100 / $median;
                // The unrounded value decides.
                if ($rate * 100 < self::SLOW_PERCENT * $median) {
                    $computer['slow'][] = $stage;
                }
            }
            unset($computer['set']);
            if ([] !== $computer['slow']) {
                $slow++;
                $models[$key]['slow']++;
            }
        }
        unset($computer);

        usort(
            $computers,
            function ($a, $b) {
                return ([] === $a['slow']) <=> ([] === $b['slow'])
                    ?: strnatcasecmp($a['hostName'], $b['hostName'])
                    ?: $a['hostID'] <=> $b['hostID'];
            }
        );
        // By name, with the unknown model last.
        uksort(
            $models,
            function ($a, $b) use ($models) {
                return ('' === $a) <=> ('' === $b)
                    ?: strnatcasecmp($models[$a]['label'], $models[$b]['label'])
                    ?: strcmp($a, $b);
            }
        );

        return [
            'tested' => count($computers),
            'compared' => count($medians),
            'slow' => $slow,
            'models' => $models,
            'computers' => $computers
        ];
    }
}
