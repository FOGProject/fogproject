<?php
/**
 * One Storage Sync state: a sync item or snapin on one target node.
 *
 * PHP version 7.4+
 *
 * @category SyncState
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One Storage Sync state (schema step 533).
 *
 * The replicator writes a row for each kind, item and target node through
 * SyncStateManager::record(). ssItemID is a syncPaths id or a snapins id, by
 * ssKind, so the row has no foreign key on it.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses: the rows are internal to the
 * replicator and the Storage Sync overview. This class exists only because
 * FOGManagerController loads the item class of its manager.
 *
 * @category SyncState
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncState extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'syncStates';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ssID',
        'kind' => 'ssKind',
        'itemID' => 'ssItemID',
        'nodeID' => 'ssNodeID',
        'state' => 'ssState',
        'lastCheck' => 'ssLastCheck',
        'lastChange' => 'ssLastChange',
        'message' => 'ssMessage'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'kind',
        'itemID',
        'nodeID',
        'state'
    ];
}
