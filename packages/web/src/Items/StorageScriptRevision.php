<?php
/**
 * The storage script revision object
 *
 * PHP version 7.4+
 *
 * @category StorageScriptRevision
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One stored version of a post-download or post-init script (#2322).
 *
 * The script editor writes a row for every save, create, restore and delete.
 * The content is root-run script text, so this is not a REST class: it is
 * not in Route::$validClasses, and the editor page is the only reader. The
 * page applies the storage group rule to every row it reads.
 *
 * @category StorageScriptRevision
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageScriptRevision extends FOGController
{
    /**
     * The revision table
     *
     * @var string
     */
    protected $databaseTable = 'storageScriptRevisions';
    /**
     * The revision table fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ssrID',
        // The root key of StorageScripts::ROOTS.
        'root' => 'ssrRoot',
        'name' => 'ssrName',
        // No foreign key: the history outlives the storage group.
        'storagegroupID' => 'ssrStorageGroupID',
        // baseline, save, create, restore or delete.
        'action' => 'ssrAction',
        // '' for a delete.
        'hash' => 'ssrHash',
        // '' for a delete.
        'content' => 'ssrContent',
        'createdBy' => 'ssrCreatedBy',
        'createdTime' => 'ssrCreatedTime'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'root',
        'name',
        'storagegroupID',
        'action',
        // A BLOB column has no DEFAULT (schema 504).
        'content'
    ];
}
