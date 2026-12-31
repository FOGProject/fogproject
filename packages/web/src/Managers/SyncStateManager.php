<?php
/**
 * Sync state manager class
 *
 * PHP version 7.4+
 *
 * @category SyncStateManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Service\NodeWrites;

/**
 * Sync state manager class
 *
 * Writes the syncStates rows (schema step 533). The unique key is
 * (ssKind, ssItemID, ssNodeID): one row for each sync item or snapin and
 * target node. FOGService::replicateItems() is the writer.
 *
 * @category SyncStateManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncStateManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'syncStates';
    /**
     * The kinds a row can have.
     *
     * @var array
     */
    const KINDS = ['syncpath', 'snapin'];
    /**
     * The states a row can have.
     *
     * @var array
     */
    const STATES = [
        'insync',
        'copying',
        'running',
        'offline',
        'failed',
        'refused',
        'pending'
    ];
    /**
     * Records what the replicator decided for one item on one target node.
     *
     * One upsert on the unique key. ssLastCheck is set at every call.
     * ssLastChange is set when the row is new, and when the stored state
     * differs from the new one. The ssLastChange assignment comes BEFORE the
     * ssState assignment: MySQL and MariaDB evaluate the assignments left to
     * right, so ssState still holds the old value in the test.
     *
     * @param string $kind    syncpath or snapin.
     * @param int    $itemID  The sync item or the snapin.
     * @param int    $nodeID  The target storage node.
     * @param string $state   One of STATES.
     * @param string $message The reason, as the log line carries it.
     *
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server.
     */
    public function record(
        string $kind,
        int $itemID,
        int $nodeID,
        string $state,
        string $message = ''
    ) {
        // The caller's catch logs a refusal; no row is written.
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException(
                sprintf('Unknown sync state kind: %s', $kind)
            );
        }
        if (!in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException(
                sprintf('Unknown sync state: %s', $state)
            );
        }
        $sql = 'INSERT INTO `syncStates`'
            . ' (`ssKind`,`ssItemID`,`ssNodeID`,`ssState`,`ssLastCheck`,'
            . '`ssLastChange`,`ssMessage`)'
            . ' VALUES (?,?,?,?,NOW(),NOW(),?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `ssLastChange` = IF(`ssState` <> VALUES(`ssState`), NOW(),'
            . ' `ssLastChange`),'
            . ' `ssState` = VALUES(`ssState`),'
            . ' `ssLastCheck` = NOW(),'
            . ' `ssMessage` = VALUES(`ssMessage`)';
        // A storage node writes nothing (#2988, ADR 0062).
        if (!NodeWrites::route(
            [
                'op' => 'syncState',
                'kind' => $kind,
                'item' => $itemID,
                'node' => $nodeID,
                'state' => $state,
                'message' => mb_substr($message, 0, 1024),
            ]
        )) {
            return 0;
        }
        // ssMessage is varchar(1024): a longer reason would refuse the write
        // in strict mode.
        $st = self::$DB->link()->prepare($sql);
        return $st->execute(
            [$kind, $itemID, $nodeID, $state, mb_substr($message, 0, 1024)]
        ) ? $st->rowCount() : false;
    }
    /**
     * The state that is stored for one item on one target node.
     *
     * @param string $kind   syncpath or snapin.
     * @param int    $itemID The sync item or the snapin.
     * @param int    $nodeID The target storage node.
     *
     * @throws \PDOException When the read fails.
     *
     * @return string|null Null when there is no row.
     */
    public function stored(string $kind, int $itemID, int $nodeID): ?string
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ssState` FROM `syncStates` WHERE `ssKind` = ? AND `ssItemID` = ? AND `ssNodeID` = ?'
        );
        $st->execute([$kind, $itemID, $nodeID]);
        $state = $st->fetchColumn();
        return false === $state ? null : (string)$state;
    }
}
