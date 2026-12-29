<?php
/**
 * One request to restore an archived generation of an image as a new image.
 *
 * PHP version 7.4+
 *
 * @category ImageRestore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One restore request of the archive tier (schema step 564, #2331).
 *
 * The request route writes the row with the state `queued`, beside the new
 * (disabled) image it made. The state is queued, running, placing, done or
 * failed. irChecked is `manifest` or `ingest`: what the rebuilt files were
 * checked against.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses: the rows are internal to
 * the archive tier. The only entry points are the image generation routes.
 *
 * @category ImageRestore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageRestore extends FOGController
{
    /**
     * The states ImageRestoreManager writes, in the order of a restore.
     */
    const STATES = ['queued', 'running', 'placing', 'done', 'failed'];
    /**
     * What a finished restore was checked against.
     */
    const CHECKED = ['manifest', 'ingest'];
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'imageRestore';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'irID',
        'sourceImageID' => 'irSourceImageID',
        'generation' => 'irGeneration',
        'newImageID' => 'irNewImageID',
        'state' => 'irState',
        'checked' => 'irChecked',
        'message' => 'irMessage',
        'created' => 'irCreated'
    ];
    /**
     * The required fields. irCreated is a NOT NULL date, so it is required
     * (tests/date-columns-nullable.test.php).
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'sourceImageID',
        'newImageID',
        'generation',
        'created'
    ];
}
