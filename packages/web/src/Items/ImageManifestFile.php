<?php
/**
 * One file of an image manifest: its relative path, size and sha256.
 *
 * PHP version 7.4+
 *
 * @category ImageManifestFile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One file of an image manifest (schema step 519, #2429).
 *
 * The manifest of one generation of an image is the authoritative list of its
 * files. The master of the image's primary group records it, and every node
 * is compared against it. The path is relative to the image folder.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses: the rows are internal to the
 * image verification service.
 *
 * @category ImageManifestFile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageManifestFile extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'imageManifestFiles';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'imfID',
        'imageID' => 'imfImageID',
        'generation' => 'imfGeneration',
        'path' => 'imfPath',
        'size' => 'imfSize',
        'sha256' => 'imfSha256',
        'createdAt' => 'imfCreatedAt'
    ];
    /**
     * The required fields. imfCreatedAt is a NOT NULL date with no default, so
     * it is required (tests/date-columns-nullable.test.php).
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'imageID',
        'path',
        'sha256',
        'createdAt'
    ];
}
