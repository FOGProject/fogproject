<?php
/**
 * One cached file hash: a node's own file, its size, mtime and sha256.
 *
 * PHP version 7.4+
 *
 * @category FileHash
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One cached file hash (schema step 519, #2429).
 *
 * A row is a cache of one file on one storage node, by path text: the
 * node's ftppath joined with the item path and the file, as the replicator
 * names it, normalized by FileHashCache::normalizePath(). It is not the real
 * path.
 * FileHashCache reads and writes it. The size and the mtime say whether the
 * hash still describes the file (the ctime is the node's own; the replicator
 * compares only the size and the mtime). The cache is a copy of the node's own file,
 * so FileHashCache overwrites the row for the same node and path, which is
 * intended.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses: the rows are internal to the
 * replicator and the image verification service.
 *
 * @category FileHash
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FileHash extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'fileHashes';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'fhID',
        'nodeID' => 'fhNodeID',
        'path' => 'fhPath',
        'pathHash' => 'fhPathHash',
        'size' => 'fhSize',
        'mtime' => 'fhMtime',
        'ctime' => 'fhCtime',
        'sha256' => 'fhSha256',
        'hashedAt' => 'fhHashedAt'
    ];
    /**
     * The required fields. fhHashedAt is a NOT NULL date with no default, so
     * it is required (tests/date-columns-nullable.test.php).
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'nodeID',
        'path',
        'pathHash',
        'sha256',
        'hashedAt'
    ];
}
