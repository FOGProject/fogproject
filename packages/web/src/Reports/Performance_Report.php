<?php
/**
 * Which computers are slower than others of the same model.
 *
 * PHP version 7.4+
 *
 * @category Performance_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Reports;

use FOG\Audit\ImagingPerformanceStats;
use FOG\Audit\PerformanceStats;
use FOG\Audit\ReportWindow;
use FOG\Auth\Authorization;
use FOG\Items\HostPerfTest;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Pages\ReportManagement;

/**
 * Which computers are slower than others of the same model (#4090).
 *
 * The Performance tab of a host shows the runs of that host. This report
 * compares the newest run of each host with the median of its model. The
 * calculation is in PerformanceStats.
 *
 * GATED ON `host`, as the Performance tab is.
 *
 * @category Performance_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Performance_Report extends ReportManagement
{
    /**
     * How far back the report looks when nobody has said.
     *
     * @var string
     */
    const DEFAULT_WINDOW = '-365 days';
    /**
     * What a tile opens. See ReportManagement::SHOW.
     *
     * @var array<string, array{string, bool}>
     */
    const SHOW = [
        'computers' => ['performance-report-computers', false],
        'models' => ['performance-report-models', false],
        'slow' => ['performance-report-computers', true],
        'imaging' => ['performance-report-imaging', false]
    ];
    /**
     * Display page.
     *
     * @return void
     */
    public function file()
    {
        $this->title = self::reportTitle();

        if ('imaging' === self::shown() && Authorization::can('task.view')) {
            $this->_imagingFile();
            return;
        }

        $this->headerData = [
            _('Host'),
            _('Model'),
            _('Disk'),
            _('Network (on the wire)'),
            _('Decompression'),
            _('Slow stages'),
            _('Deploy limited by'),
            _('Date')
        ];
        $this->attributes = [
            [], [], [], [], [], [], [], []
        ];

        [$start, $end] = ReportWindow::fromRequest(self::DEFAULT_WINDOW);
        $report = PerformanceStats::report($start, $end);
        $chosen = self::_chosenModel();

        echo '<div class="card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';

        echo self::_viewLinks($start, $end, $chosen, false);

        echo self::renderReportWindow(
            'performance-report',
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            self::_modelSelect($report['models'], $chosen)
        );

        printf(
            '<p class="text-muted">%s %s</p>',
            \Initiator::e(
                _(
                    'Slow means slower than the others, not faulty. Check '
                    . 'the network path, the storage node and the type of '
                    . 'the disk first.'
                )
            ),
            \Initiator::e(_('All rates are in MB/s.'))
        );

        if ($report['tested'] < 1) {
            printf(
                '<div class="alert alert-info">%s</div>',
                \Initiator::e(
                    PerformanceStats::hasResults()
                        ? _('No results in this range.')
                        : _(
                            'No Performance Test results yet. Start the task '
                            . 'from the Advanced tasks of a host or a group.'
                        )
                )
            );
        }

        echo self::renderReportCap(
            $report['truncated'],
            PerformanceStats::MAX_ROWS
        );

        // A chosen model filters the computers, so the two tiles that open
        // the computers count that model only.
        $more = '' === $chosen ? [] : ['model' => $chosen];
        $counts = '' === $chosen
            ? ['computers' => $report['tested'], 'slow' => $report['slow']]
            : ($report['models'][$chosen] ?? ['computers' => 0, 'slow' => 0]);
        $tiles = [
            [
                'value' => $counts['computers'],
                'label' => _('Computers tested'),
                'show' => 'computers'
            ],
            [
                'value' => $report['compared'],
                'label' => _('Models compared'),
                'show' => 'models'
            ],
            [
                'value' => $counts['slow'],
                'label' => _('Slow computers'),
                'warn' => true,
                'show' => 'slow'
            ]
        ];
        echo self::renderStatTiles(
            self::linkTiles($tiles, $start, $end, $more),
            4
        );
        $line = self::filterLine($tiles, $start, $end, $more);

        $tabs = [
            [
                'name' => _('By model'),
                'id' => 'performance-report-models',
                'generator' => function () use ($report) {
                    self::_modelTable($report['models']);
                }
            ],
            [
                'name' => _('Computers'),
                'id' => 'performance-report-computers',
                'generator' => function () use ($line) {
                    echo $line;
                    printf(
                        '<p class="text-muted">%s</p>',
                        \Initiator::e(
                            _(
                                'Deploy limited by: Compares uncompressed '
                                . 'rates.'
                            )
                        )
                    );
                    $this->render(12, 'performancereport-table');
                }
            ]
        ];
        // A chosen model filters the computers only, so it opens them.
        $open = self::shownTab();
        if ('' === $open && '' !== $chosen) {
            $open = 'performance-report-computers';
        }
        echo self::tabFields($tabs, 0, $open);

        echo '</div>';
        echo '</div>';
    }
    /**
     * The rows this report serves.
     *
     * The chosen model filters them after the medians, so the choice does
     * not change a percentage.
     *
     * @return array
     */
    protected function reportRows()
    {
        [$start, $end] = ReportWindow::fromRequest(self::DEFAULT_WINDOW);
        if ('imaging' === self::shown()) {
            return self::_imagingRows($start, $end);
        }
        $report = PerformanceStats::report($start, $end);
        $chosen = self::_chosenModel();
        $stages = self::_stageLabels();
        $slowOnly = 'slow' === self::shownFilter();

        $data = [];
        foreach ($report['computers'] as $row) {
            if ('' !== $chosen && $chosen !== $row['model']) {
                continue;
            }
            if ($slowOnly && [] === $row['slow']) {
                continue;
            }
            $slow = array_intersect_key($stages, array_flip($row['slow']));
            $date = self::toDisplayStored($row['date']);
            $data[] = [
                'hostLink' => self::entityLink(
                    'host',
                    $row['hostID'],
                    $row['hostName']
                ),
                'model' => $row['label'],
                'disk' => self::_rate($row, 'disk'),
                'network' => $row['noRatio']
                    ? _('not compared')
                    : self::_rate($row, 'network'),
                'cpu' => self::_rate($row, 'cpu'),
                'slow' => [] === $slow
                    ? ''
                    : sprintf(_('Slow: %s'), implode(', ', $slow)),
                'bottleneck' => $stages[$row['bottleneck']] ?? '',
                'date' => $date->format('Y-m-d H:i:s'),
                'date__display' => $date->format(
                    self::displayFormat('datetime')
                )
            ];
        }

        return [
            'data' => $data,
            'truncated' => $report['truncated']
        ];
    }

    /**
     * The two views share the time range and model choice.
     *
     * @param \DateTime $start  Lower bound
     * @param \DateTime $end    Upper bound
     * @param string    $chosen Model filter
     * @param bool      $imaging Whether the imaging view is active
     *
     * @return string
     */
    private static function _viewLinks($start, $end, $chosen, $imaging)
    {
        if (!Authorization::can('task.view')) {
            return '';
        }
        $more = '' === $chosen ? [] : ['model' => $chosen];
        $links = '';
        foreach (['computers' => _('Performance Tests'), 'imaging' => _('Imaging tasks')] as $show => $label) {
            $active = $imaging === ('imaging' === $show);
            $links .= sprintf(
                '<a class="nav-link%s"%s href="%s">%s</a>',
                $active ? ' active' : '',
                $active ? ' aria-current="page"' : '',
                \Initiator::e(self::showUrl($show, $start, $end, $more)),
                \Initiator::e($label)
            );
        }
        return '<nav class="nav nav-pills mb-3">' . $links . '</nav>';
    }

    /**
     * Display the imaging view with the regular report controls.
     *
     * @return void
     */
    private function _imagingFile()
    {
        [$start, $end] = ReportWindow::fromRequest(self::DEFAULT_WINDOW);
        $report = self::_imagingRows($start, $end);
        $chosen = self::_chosenModel();
        $this->headerData = [
            _('Host'), _('Model'), _('Operation'), _('State'), _('Finished'),
            _('Task duration (s)'), _('Last reported imaging rate (MB/s)')
        ];
        $this->attributes = [
            ['width' => '11%'], ['width' => '14%'], ['width' => '9%'],
            ['width' => '8%'], ['width' => '21%'], ['width' => '13%'],
            ['width' => '24%']
        ];

        echo '<div class="card"><div class="card-header"><h4 class="card-title">';
        echo $this->title;
        echo '</h4></div><div class="card-body">';
        echo self::_viewLinks($start, $end, $chosen, true);
        echo self::renderReportWindow(
            'performance-report',
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            '<input type="hidden" name="show" value="imaging">'
                . self::_modelSelect($report['models'], $chosen)
        );
        printf(
            '<p class="text-muted">%s</p>',
            \Initiator::e(_(
                'Total task duration is the elapsed time from In Progress to the recorded finish. '
                . 'For a Partclone run, the rate is the last Partclone rate reported by FOS. '
                . 'The history does not identify the imaging engine. Average and network '
                . 'throughput are unavailable. Older runs and captures may have no stored rate.'
            ))
        );
        echo self::renderReportCap($report['truncated'], ImagingPerformanceStats::MAX_ROWS);
        $this->render(12, 'performance-imaging-table');
        echo '</div></div>';
    }

    /**
     * Shape the same scoped data for the grid and both CSV methods.
     *
     * @param \DateTime $start Lower bound
     * @param \DateTime $end   Upper bound
     *
     * @return array
     */
    private static function _imagingRows($start, $end)
    {
        $report = ImagingPerformanceStats::report($start, $end);
        $chosen = self::_chosenModel();
        $capture = TaskType::captureIDs();
        $multicast = TaskType::multicastIDs();
        $states = [];
        $models = [];
        $data = [];
        foreach ($report['rows'] as $row) {
            $model = PerformanceStats::modelKey($row['modelID'], $row['sysman'], $row['sysproduct']);
            $label = PerformanceStats::modelLabel($model, $row);
            $models[$model] = ['label' => $label];
            if ('' !== $chosen && $model !== $chosen) {
                continue;
            }
            $type = (int)$row['typeID'];
            $operation = _('Unicast');
            if (in_array($type, $capture, true)) {
                $operation = _('Capture');
            } elseif (in_array($type, $multicast, true)) {
                $operation = _('Multicast');
            }
            $state = (int)$row['stateID'];
            $states[$state] = $states[$state] ?? (string)(new TaskState($state))->get('name');
            $data[] = [
                'hostLink' => self::entityLink('host', $row['hostID'], (string)$row['hostName']),
                'model' => $label,
                'operation' => $operation,
                'state' => $states[$state],
                'finished' => self::storedStamp($row['ended'], false),
                'finished__display' => self::storedStamp($row['ended'], false, true),
                'duration' => null !== $row['duration'] && (int)$row['duration'] >= 0
                    ? (int)$row['duration'] : _('Not recorded'),
                'rate' => (float)$row['rate'] > 0
                    ? round((float)$row['rate'] / 60000000, 2) : _('Not recorded')
            ];
        }
        return ['data' => $data, 'models' => $models, 'truncated' => $report['truncated']];
    }
    /**
     * The stages of a deploy, by the name FOS reports.
     *
     * @return array
     */
    private static function _stageLabels()
    {
        return [
            'disk' => _('disk'),
            'network' => _('network'),
            'cpu' => _('decompression')
        ];
    }
    /**
     * A rate, with its percentage of the median when there is one.
     *
     * @param array  $row   a computer from PerformanceStats::compare()
     * @param string $stage disk, network or cpu
     *
     * @return string
     */
    private static function _rate(array $row, $stage)
    {
        $rate = $row['rates'][$stage];
        if (null === $rate) {
            return HostPerfTest::formatRate(0);
        }
        $percent = $row['percents'][$stage];

        return null === $percent
            ? sprintf('%d', round($rate))
            : sprintf('%d (%d %%)', round($rate), round($percent));
    }
    /**
     * The model the URL names, or '' for all of them.
     *
     * @return string
     */
    private static function _chosenModel()
    {
        $model = (string)filter_input(INPUT_GET, 'model');

        return preg_match('/^(id:[0-9]+|inv:[A-Za-z0-9_-]+)$/D', $model)
            ? $model
            : '';
    }
    /**
     * The model choice, for the window form.
     *
     * @param array  $models the models from PerformanceStats::compare()
     * @param string $chosen the chosen model
     *
     * @return string
     */
    private static function _modelSelect(array $models, $chosen)
    {
        // The unknown model has no key, so nobody can choose it.
        $options = ['' => _('All models')];
        foreach ($models as $key => $model) {
            if ('' !== $key) {
                $options[$key] = $model['label'];
            }
        }
        // A model with no result in this range stays chosen, so a change of
        // the dates does not lose it.
        if (!isset($options[$chosen])) {
            $options[$chosen] = _('Chosen model (no results in this range)');
        }

        $html = '<div class="col-md-4">'
            . self::makeLabel(
                'col-form-label',
                'performance-report-model',
                _('Model')
            )
            . '<select class="form-select" id="performance-report-model" '
            . 'name="model">';
        foreach ($options as $key => $label) {
            $html .= sprintf(
                '<option value="%s"%s>%s</option>',
                \Initiator::e($key),
                $chosen === $key ? ' selected' : '',
                \Initiator::e($label)
            );
        }

        return $html . '</select></div>';
    }
    /**
     * Prints the table with one row for each model.
     *
     * @param array $models the models from PerformanceStats::compare()
     *
     * @return void
     */
    private static function _modelTable(array $models)
    {
        $rows = '';
        foreach ($models as $model) {
            $rows .= '<tr><td>' . \Initiator::e($model['label']) . '</td>'
                . sprintf('<td data-order="%1$d">%1$d</td>', $model['computers']);
            foreach ($model['medians'] as $medians) {
                $lines = [];
                foreach ($medians as $set) {
                    // The sample is the name of an image file.
                    $image = implode(', ', array_diff([
                        $set['format'],
                        Authorization::can('image.view') ? $set['sample'] : ''
                    ], ['']));
                    $lines[] = \Initiator::e(
                        sprintf('%d', round($set['median']))
                        . ('' === $image ? '' : ' (' . $image . ')')
                    );
                }
                $cell = implode('<br>', $lines) ?: '-';
                // Sorted by the first median, as the cell shows it.
                $rows .= sprintf(
                    '<td data-order="%d" data-search="%s">%s</td>',
                    '-' === $cell ? -1 : round($medians[0]['median']),
                    str_replace('<br>', ' ', $cell),
                    $cell
                );
            }
            $rows .= sprintf('<td data-order="%1$d">%1$d</td></tr>', $model['slow']);
        }
        echo self::listTable(
            'performanceModelsTable',
            [
                _('Model'),
                _('Computers'),
                _('Median disk'),
                _('Median network (on the wire)'),
                _('Median decompression'),
                _('Slow computers')
            ],
            $rows
        );
    }
}
