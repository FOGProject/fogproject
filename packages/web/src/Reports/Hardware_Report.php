<?php
/**
 * What hardware the fleet is actually made of.
 *
 * PHP version 7.4+
 *
 * @category Hardware_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Reports;

use FOG\Audit\InventoryStats;
use FOG\Audit\ReportWindow;
use FOG\Pages\ReportManagement;
use FOG\Router\Route;

/**
 * What hardware the fleet is actually made of.
 *
 * ADR 0030's hardware subject. Inventory Report, the report next to this
 * one, prints all 36 inventory columns for every machine -- it answers
 * "what did we record about this host" and is exactly the shape ADR 0030
 * was opened about. This answers "what is the fleet made of": how many
 * machines are still on 4GB, which models are about to need replacing,
 * whether the last batch of registrations got inventoried at all. Same
 * rows, and none of those were askable.
 *
 * ITS GRID IS A SUMMARY, not a second copy of that one. Seven columns, so
 * a slice of a chart can be read as machines; the full record stays one
 * click away on Inventory Report and on the host's own tab.
 *
 * THE WINDOW IS AS-OF, the same meaning Fleet Report gives it, and the page
 * says so out loud for the same reason. The breakdowns describe the whole
 * estate; the range picks out inventory RECORDED inside it, which is the
 * freshness half of the picture -- a census whose data is two years old is
 * a census of a fleet that no longer exists.
 *
 * GATED ON `host`. Authorization already maps the `inventory` node onto
 * `host`, so this lands where the Inventory tab already is. Narrows against
 * the default `report` node (ADR 0030 decision 4); nothing anyone holds
 * today gets wider.
 *
 * @category Hardware_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Hardware_Report extends ReportManagement
{
    /**
     * Every other column is a value from the inventory row or the host name.
     *
     * @var array|null
     */
    protected static $markupColumns = ['hostLink'];
    /**
     * How far back "recently inventoried" reaches when nobody has said.
     *
     * A quarter, matching Fleet Report, because the two are read together
     * and a different default on each would make the same date range mean
     * different things depending on which tab you came from.
     *
     * @var string
     */
    const DEFAULT_WINDOW = '-90 days';
    /**
     * What a tile opens. See ReportManagement::SHOW.
     *
     * @var array<string, array{string, bool}>
     */
    const SHOW = [
        'inventory' => ['hardware-report-inventory', false],
        'make' => ['hardware-report-make', false],
        'recorded' => ['hardware-report-inventory', true]
    ];
    /**
     * See ReportManagement::ALL_ROWS.
     *
     * @var string
     */
    const ALL_ROWS = 'inventory';
    /**
     * See ReportManagement::graphs().
     *
     * @return array
     */
    protected static function graphs()
    {
        $breakdown = [
            'series' => _('Machines'),
            'labels' => ['' => _('Not reported')]
        ];

        return [
            'hardware-vendor' => ['title' => _('Manufacturers')] + $breakdown,
            'hardware-model' => ['title' => _('Models')] + $breakdown,
            'hardware-memory' => ['title' => _('Memory')] + $breakdown,
            'hardware-cpu' => ['title' => _('Processors')] + $breakdown,
            'hardware-recorded' => [
                'title' => _('Inventory recorded per day'),
                'series' => _('Records'),
                'day' => true
            ]
        ];
    }
    /**
     * Display page.
     *
     * @return void
     */
    public function file()
    {
        $this->title = self::reportTitle();

        $otherTagHeadings = [_('Other Primary'), _('Other Secondary')];
        [$otherLabel1, $otherLabel2] = self::otherTagLabels($otherTagHeadings);
        $this->headerData = [
            _('Host Name'),
            // User set information
            _('Primary User'),
            \Initiator::e($otherLabel1),
            \Initiator::e($otherLabel2),
            // System
            _('System Manufacturer'),
            _('System Product'),
            _('System Version'),
            _('System Serial'),
            _('System UUID'),
            _('System Type'),
            // BIOS
            _('BIOS Version'),
            _('BIOS Vendor'),
            _('BIOS Date'),
            // Motherboard
            _('Motherboard Manufacturer'),
            _('Motherboard Product Name'),
            _('Motherboard Version'),
            _('Motherboard Serial'),
            _('Motherboard Asset'),
            // CPU
            _('CPU Manufacturer'),
            _('CPU Version'),
            _('CPU Current Speed'),
            _('CPU Maximum Speed'),
            // Memory
            _('System Memory Available'),
            // Hard Disk
            _('Hard Disk Model'),
            _('Hard Disk Serial'),
            _('Hard Disk Firmware'),
            // Case
            _('Case Manufacturer'),
            _('Case Version'),
            _('Case Serial'),
            _('Case Asset'),
            // GPU
            _('GPU Vendors'),
            _('GPU Products'),
            // Name of host
            _('Hostname'),
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
        ];

        [$start, $end] = ReportWindow::fromRequest(self::DEFAULT_WINDOW);
        $totals = InventoryStats::totals($start, $end);
        $vendors = InventoryStats::breakdown('manufacturer', $start, $end);
        $models = InventoryStats::breakdown('model', $start, $end);
        $memory = InventoryStats::breakdown('memory', $start, $end);
        $cpus = InventoryStats::breakdown('cpu', $start, $end);
        $recorded = InventoryStats::recordedPerDay($start, $end);

        echo '<div class="card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';

        echo self::renderReportWindow(
            'hardware-report',
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s')
        );

        // Said on the page, not just in the docblock. See the class note.
        printf(
            '<p class="text-muted">%s</p>',
            \Initiator::e(
                _(
                    'The breakdowns cover every inventoried machine. '
                    . 'The range selects inventory recorded inside it.'
                )
            )
        );

        $tiles = [
            [
                'value' => $totals['records'],
                'label' => _('Inventoried'),
                'show' => 'inventory'
            ],
            [
                'value' => $totals['vendors'],
                'label' => _('Manufacturers'),
                'show' => 'make'
            ],
            [
                'value' => $totals['models'],
                'label' => _('Models'),
                'show' => 'make'
            ],
            [
                'value' => $totals['recorded'],
                'label' => _('Recorded in range'),
                'show' => 'recorded'
            ]
        ];
        echo self::renderStatTiles(self::linkTiles($tiles, $start, $end), 4);
        $line = self::filterLine($tiles, $start, $end);

        echo self::tabFields(
            [
                [
                    'name' => _('Make and model'),
                    'id' => 'hardware-report-make',
                    'generator' => function () use ($vendors, $models, $start, $end) {
                        echo '<div class="row">';
                        echo self::renderGraph(
                            'doughnut',
                            ['hardware-vendor' => $vendors],
                            6,
                            $start,
                            $end
                        );
                        echo self::renderGraph(
                            'doughnut',
                            ['hardware-model' => $models],
                            6,
                            $start,
                            $end
                        );
                        echo '</div>';
                    }
                ],
                [
                    'name' => _('Capability'),
                    'id' => 'hardware-report-capability',
                    'generator' => function () use ($memory, $cpus, $start, $end) {
                        echo '<div class="row">';
                        echo self::renderGraph(
                            'doughnut',
                            ['hardware-memory' => $memory],
                            6,
                            $start,
                            $end
                        );
                        echo self::renderGraph(
                            'doughnut',
                            ['hardware-cpu' => $cpus],
                            6,
                            $start,
                            $end
                        );
                        echo '</div>';
                    }
                ],
                [
                    'name' => _('Freshness'),
                    'id' => 'hardware-report-freshness',
                    'generator' => function () use ($recorded, $start, $end) {
                        echo '<div class="row">';
                        echo self::renderGraph(
                            'line',
                            ['hardware-recorded' => $recorded],
                            12,
                            $start,
                            $end
                        );
                        echo '</div>';
                    }
                ],
                [
                    'name' => _('Inventory'),
                    'id' => 'hardware-report-inventory',
                    'generator' => function () use ($line) {
                        echo $line;
                        // The whole record, not a summary of it. Five
                        // columns show by default and the other 28 are
                        // behind the Column Visibility button, which is
                        // already in reportButtons -- so a slice of a chart
                        // above can be read as machines without this
                        // becoming a wall of 33 columns.
                        $this->render(12, 'hardwarereport-table');
                    }
                ]
            ],
            0,
            self::shownTab()
        );

        echo '</div>';
        echo '</div>';
    }
    /**
     * The rows this report serves.
     *
     * Split from the emit so the grid and the CSV export run the same
     * query -- see ReportManagement::exportAll().
     *
     * @return array
     */
    protected function reportRows()
    {
        [$start, $end] = ReportWindow::fromRequest(self::DEFAULT_WINDOW);
        $graph = self::graphFilter();
        if ([] !== $graph) {
            // An empty list of ids is still a filter, and gives no rows.
            Route::listem(
                'inventory',
                ['id' => InventoryStats::recordIDs($start, $end, $graph)]
            );
        } elseif ('recorded' === self::shownFilter()) {
            Route::listem(
                'inventory',
                InventoryStats::recordedFilter($start, $end)
            );
        } else {
            Route::listem('inventory');
        }

        // Decoded rather than echoed straight through, because exportAll()
        // needs the rows as data and Route hands its payload back encoded.
        // getList() re-encodes; that round trip costs a fraction of the
        // query it wraps and buys one read path instead of two.
        return (array) json_decode(Route::getData(), true);
    }
}
