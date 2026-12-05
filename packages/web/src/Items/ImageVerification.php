<?php
/**
 * The integrity state of one image on one storage node.
 *
 * PHP version 7.4+
 *
 * @category ImageVerification
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * The integrity state of one image on one storage node (schema step 519,
 * #2429).
 *
 * One row for each image and node. The FOGImageVerify service writes it. The
 * Integrity tab and the REST listing read it.
 *
 * The state is one of notverified, pending, verified, failed or unavailable.
 * "Stale" is not stored: it is derived, the state is verified or failed and
 * the row's generation differs from the image's. ImageIntegrity::derive()
 * decides it.
 *
 * The failures are JSON {"count": N, "items": [{path, problem}, ...]}: the
 * true count, and the first ImageIntegrity::MAX_FAILURES items, problem being
 * missing, size, checksum or extra.
 *
 * @category ImageVerification
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageVerification extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'imageVerifications';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ivID',
        'imageID' => 'ivImageID',
        'nodeID' => 'ivNodeID',
        'generation' => 'ivGeneration',
        'state' => 'ivState',
        'requested' => 'ivRequested',
        'requestedAt' => 'ivRequestedAt',
        'lastAttempt' => 'ivLastAttempt',
        'lastSuccess' => 'ivLastSuccess',
        'lastSuccessGeneration' => 'ivLastSuccessGeneration',
        'readAt' => 'ivReadAt',
        'repairAt' => 'ivRepairAt',
        'repairAttempts' => 'ivRepairAttempts',
        'duration' => 'ivDuration',
        'failures' => 'ivFailures',
        'message' => 'ivMessage'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'imageID',
        'nodeID'
    ];
}
