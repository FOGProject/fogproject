<?php
/**
 * One archived generation of an image, or a capture waiting to be archived.
 *
 * PHP version 7.4+
 *
 * @category ImageArchive
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One archived generation of an image (schema step 558, #2331).
 *
 * TaskQueue::_moveUpload() writes the row with the state `pending` when it
 * moves the replaced generation to the node's .chunks/fog-<ID>/pending
 * folder. The state is pending, archived, deleting or broken. The path is
 * relative to the node's ftppath. FOGImageVerify moves the row on (S2,
 * ImageVerify::_archiveSettle()): pending to archived once the generation
 * is in the chunk store, archived to deleting past the newest
 * IMAGEARCHIVEGENERATIONS, and pending to broken when its folder is gone
 * with no .done.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses: the rows are internal to
 * the archive tier.
 *
 * @category ImageArchive
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageArchive extends FOGController
{
    /**
     * The states ImageArchiveManager and TaskQueue write.
     */
    const STATES = ['pending', 'archived', 'broken', 'deleting'];
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'imageArchive';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'iaID',
        'imageID' => 'iaImageID',
        'generation' => 'iaGeneration',
        'nodeID' => 'iaNodeID',
        'state' => 'iaState',
        'pendingPath' => 'iaPendingPath',
        'bytes' => 'iaBytes',
        'created' => 'iaCreated',
        'protected' => 'iaProtected',
        'label' => 'iaLabel',
        'captureSettings' => 'iaCaptureSettings'
    ];
    /**
     * The required fields. iaCreated is a NOT NULL date, so it is required
     * (tests/date-columns-nullable.test.php). iaGeneration is NOT NULL with no
     * default, so it is required too, and 0 is a real value: the first capture
     * over an image that has never been captured since generations began
     * archives generation 0 (tests/optional-columns-carry-defaults.test.php).
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'imageID',
        'generation',
        'nodeID',
        'created'
    ];
}
