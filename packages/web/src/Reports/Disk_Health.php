<?php
/**
 * Disk Health report.
 *
 * PHP version 7.4+
 *
 * @category Disk_Health
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Reports;

use FOG\Auth\Authorization;
use FOG\Items\HostDiskHealth;
use FOG\Managers\HostDiskHealthManager;
use FOG\Pages\ReportManagement;
use FOG\Router\Route;

/**
 * The hosts whose current disk health is failing or hot (#2354).
 *
 * "Current" is the host's most recent SMART report, the same definition the
 * Hosts Overview tile and the group Overview use
 * (HostDiskHealthManager::currentWorst()). A host with no issue is not
 * listed. The rows are only the hosts the user's sites reach.
 *
 * @category Disk_Health
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Disk_Health extends ReportManagement
{
    /**
     * The most rows a grid or export will carry back.
     *
     * @var int
     */
    const MAX_ROWS = 5000;
    /**
     * Display page.
     *
     * @return void
     */
    public function file()
    {
        $this->title = self::reportTitle();

        $this->headerData = [
            _('Host'),
            _('Worst result'),
            _('Disks with an issue'),
            _('Reported')
        ];
        $this->attributes = [
            [], [], [], []
        ];

        $payload = $this->reportRows();

        echo '<div class="card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';

        printf(
            '<p class="text-muted">%s</p>',
            \Initiator::e(
                _(
                    'Hosts whose most recent disk health report holds a '
                    . 'failing or hot disk. A host leaves this list when '
                    . 'its next report is clean.'
                )
            )
        );

        echo self::renderReportCap(
            $payload['truncated'],
            self::MAX_ROWS
        );

        $this->render(12, 'diskhealthreport-table');

        echo '</div>';
        echo '</div>';
    }
    /**
     * The rows this report serves.
     *
     * Split from the emit so the grid and the CSV export run the same query
     * -- see ReportManagement::exportAll().
     *
     * @return array
     */
    protected function reportRows()
    {
        $where = Authorization::scopedObjectWhere(
            'host',
            '`hosts`.`hostID`'
        );
        $issues = HostDiskHealthManager::issues(
            HostDiskHealthManager::currentWorst(
                HostDiskHealthManager::reportedHostIds($where)
            )
        );

        $names = [];
        if ($issues) {
            // The ids are array keys cast to int, so the list is safe to
            // write into the SQL.
            $rows = self::$DB->query(
                'SELECT `hostID`, `hostName` FROM `hosts` WHERE `hostID` IN ('
                . implode(',', array_map('intval', array_keys($issues))) . ')'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            foreach (is_array($rows) ? $rows : [] as $row) {
                $names[(int)$row['hostID']] = (string)$row['hostName'];
            }
        }

        // Failing before hot, then by name, so the order does not jump on
        // refresh.
        uksort(
            $issues,
            function ($a, $b) use ($issues, $names) {
                return HostDiskHealthManager::RANK[$issues[$b]['result']]
                    <=> HostDiskHealthManager::RANK[$issues[$a]['result']]
                    ?: strcmp($names[$a] ?? '', $names[$b] ?? '')
                    ?: $a <=> $b;
            }
        );

        $data = [];
        foreach (array_slice($issues, 0, self::MAX_ROWS, true) as $hostID => $health) {
            $disks = [];
            foreach ($health['issues'] as $disk) {
                // Plain text, so the CSV and the grid read the same. The
                // grid script escapes the column.
                $disks[] = trim(
                    $disk['disk'] . ' ' . $disk['model']
                    . ('' !== $disk['serial']
                        ? ' (' . $disk['serial'] . ')' : '')
                    . ' - ' . HostDiskHealth::resultLabel($disk['result'])
                );
            }
            $data[] = [
                'hostLink' => Route::entityLink(
                    'host',
                    (int)$hostID,
                    $names[$hostID] ?? ''
                ),
                'result' => HostDiskHealth::resultLabel($health['result']),
                'disks' => implode('; ', $disks),
                'date' => self::storedStamp($health['date'], true),
                'date__display' => self::storedStamp($health['date'], true, true)
            ];
        }

        // A capped list is not a complete answer.
        return [
            'data' => $data,
            'truncated' => count($issues) > self::MAX_ROWS
        ];
    }
}
