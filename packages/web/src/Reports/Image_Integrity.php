<?php
/**
 * The verification state of every copy of every image (#2429).
 *
 * PHP version 7.4+
 *
 * @category Image_Integrity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Reports;

use FOG\Pages\ReportManagement;
use FOG\Util\ImageIntegrity;

/**
 * The verification state of every copy of every image (#2429).
 *
 * One row for each storage node of each image: the rows of the image's own
 * Integrity tab (ImageIntegrity::rows()), for all the images at once, plus
 * the repair attempts. It answers "which copies are not Verified" without
 * opening each image.
 *
 * GATED ON `image`, NOT `report` (Authorization::REPORT_NODES). The rows are
 * the Integrity tab's, which is gated on image.view, so a report.view grant
 * must not read them through a different screen. The rows are bounded as the
 * image list is (Authorization::scopedObjectWhere('image')): core puts no
 * site boundary on images, so only a plugin's boundary narrows them.
 *
 * A state, not a range, so there is no window: the report shows the copies
 * as they are now.
 *
 * @category Image_Integrity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Image_Integrity extends ReportManagement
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
            _('Image'),
            _('Storage Group'),
            _('Storage Node'),
            _('State'),
            _('Copy generation'),
            _('Image generation'),
            _('Last verified'),
            _('Files read'),
            _('Problems'),
            _('Repair attempts')
        ];
        $this->attributes = [
            [], [], [], [], [], [], [], [], [], []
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
                    'The verification state of each storage node copy of '
                    . 'each image, as the image Integrity tab shows it.'
                )
            )
        );

        echo self::renderReportCap(
            $payload['truncated'],
            self::MAX_ROWS
        );

        $this->render(12, 'imageintegrityreport-table');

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
        // Bounded inside ImageIntegrity::reportRows() as the image list is
        // (a plugin's boundary only; core sets none on images).
        $result = ImageIntegrity::reportRows(self::MAX_ROWS);

        $data = [];
        foreach ($result['rows'] as $row) {
            // Whole phrases, one msgid each, so a translator can order the
            // name and the note. The terms are the Integrity tab's.
            if ($row['master'] && !$row['enabled']) {
                $node = sprintf(_('%s (master node, disabled)'), $row['node']);
            } elseif ($row['master']) {
                $node = sprintf(_('%s (master node)'), $row['node']);
            } elseif (!$row['enabled']) {
                $node = sprintf(_('%s (disabled)'), $row['node']);
            } else {
                $node = $row['node'];
            }
            // A Failed copy names its problems; an Unavailable one has only
            // the service's message. Plain text, so the CSV and the grid
            // read the same. The grid script escapes the column.
            $problems = $row['failureCount'] > 0
                ? sprintf(
                    ngettext('%d problem', '%d problems', $row['failureCount']),
                    $row['failureCount']
                )
                : $row['message'];
            $data[] = [
                'imageLink' => self::entityLink(
                    'image',
                    $row['imageID'],
                    $row['image']
                ),
                'group' => $row['group'],
                'node' => $node,
                'state' => $row['label'],
                'generation' => $row['generation'],
                'imageGeneration' => $row['imageGeneration'],
                'lastSuccess' => $row['lastSuccess'],
                'readAt' => (string)$row['readAt'],
                // The viewer's date and time format (#3154); the columns
                // above stay the sortable machine strings.
                'lastSuccess__display' => $row['lastSuccess__display'] ?? '',
                'readAt__display' => $row['readAt__display'] ?? '',
                'problems' => $problems,
                'repairAttempts' => $row['repairAttempts']
            ];
        }

        // A capped list is not a complete answer.
        return [
            'data' => $data,
            'truncated' => $result['truncated']
        ];
    }
}
