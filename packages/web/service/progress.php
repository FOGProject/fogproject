<?php
/**
 * Updates the progress information
 *
 * PHP version 7.4+
 *
 * @category Progress
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Items\Image;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Net\ReportToken;
use FOG\TaskHandling\BootToken;

/**
 * Updates the progress information
 *
 * @category Progress
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';
try {
    // Token first, then host. A token that finds an active hostless task
    // leaves the host empty; the host flow is unchanged when none was posted.
    // A token that finds no active task throws.
    $Task = BootToken::resolve();
    if (null === $Task) {
        FOGCore::getHostItem(false);
        $Task = FOGCore::$Host->get('task');
    }
    $TaskType = new TaskType($Task->get('typeID'));
    if (!$Task->isValid()) {
        throw new \Exception(
            sprintf(
                '%s: %s (%s)',
                _('No Active Task found for Host'),
                FOGCore::$Host->get('name'),
                FOGCore::$Host->get('mac')->__toString()
            )
        );
    }
    $Image = $Task->getImage();
    if (!$Image->isValid()) {
        throw new \Exception(_('Invalid image'));
    }
    $statusRaw = base64_decode(
        (string)
        (
            filter_input(INPUT_POST, 'status')
            ?: filter_input(INPUT_GET, 'status')
            ?: ''
        ),
        true
    );
    if (false === $statusRaw) {
        throw new \Exception(_('Invalid status payload'));
    }
    $imagingTasks = $TaskType->isImagingTask();
    if ($imagingTasks) {
        $str = explode('@', $statusRaw);
        $strArrsSet = (
            isset($str[0])
            && isset($str[1])
            && isset($str[2])
            && isset($str[3])
            && isset($str[4])
            && isset($str[5])
        );
        if ($strArrsSet) {
            // The link speed in Mb/s is the optional eighth field (#2391).
            // An older FOS does not send it. A value that is not 1 to 400000
            // is ignored, and the stored value stays as it was.
            if (isset($str[7])
                && 1 === preg_match('/^\d{1,6}$/', $str[7])
                && (int)$str[7] >= 1
                && (int)$str[7] <= 400000
            ) {
                $Task->set('linkMbps', (int)$str[7]);
            }
            // Keep the unit partclone sent (#2286). normalizeRate() keeps
            // only a number and a known unit, so the value is safe in HTML.
            $Task->set('bpm', Task::normalizeRate($str[0]))
                ->set('timeElapsed', strip_tags($str[1]))
                ->set('timeRemaining', strip_tags($str[2]))
                ->set('dataCopied', strip_tags($str[3]))
                ->set('dataTotal', strip_tags($str[4]))
                ->set('percent', max(0, min(100, (float)$str[5])))
                ->set('pct', max(0, min(100, (float)$str[5])))
                ->save();
        }
        if (isset($str[6])) {
            $str[6] = trim($str[6]);
        } else {
            $str[6] = '';
        }
        if (empty($str[6]) || !$Task->isCapture()) {
            return;
        }
        // The partition size goes into the image record, so it needs the
        // report token of the host's task (#2549). The progress fields above
        // do not: a FOS that does not send the token still shows progress.
        if ('' !== ReportToken::refusalForPost(FOGCore::$Host)) {
            return;
        }
        // Read again, so the save below writes only this column: the image that
        // came with the task would write its whole old row (#3806).
        $Image = new Image((int)$Image->get('id'));
        if (!$Image->wasFound()) {
            return;
        }
        if (strpos($Image->get('size'), $str[6]) !== false) {
            return;
        }
        $Image->set(
            'size',
            sprintf(
                '%s%s:',
                trim($Image->get('size')),
                $str[6]
            )
        )->save();
    }
} catch (\Exception $e) {
    echo Initiator::e($e->getMessage());
}
exit;
