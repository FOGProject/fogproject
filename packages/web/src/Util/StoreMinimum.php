<?php
/**
 * One minimum of free space for all storage pools of an image store (#4248).
 *
 * PHP version 7.4+
 *
 * @category StoreMinimum
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Router\HTTPResponseCodes;

/**
 * The free space is a fact about the disk, so each pool that is attached to one
 * store has the same minimum (ADR 0076). The value stays in
 * storageNodePaths.snpMinFree: its readers do not know about the store.
 *
 * Each write runs in a transaction that locks the row of the store first. So two
 * changes at once run one after the other, and a folder that joins the store in
 * the meantime is not missed. Only the main server calls this.
 *
 * @category StoreMinimum
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreMinimum extends FOGBase
{
    /**
     * The attached folders of the nodes that are there, each with every pool of
     * its node. PHP compares the folders: each can have its own spelling.
     *
     * @var string
     */
    private const PLACES = 'SELECT `ispAttachedStoreID`, `ispNodeID`, `ispPath`, `snpID`, `snpFtpPath`, `snpMinFree`'
        . ' FROM `imageStorePlaces` LEFT JOIN `storageNodePaths` ON `snpNodeID` = `ispNodeID`'
        . ' WHERE EXISTS (SELECT 1 FROM `nfsGroupMembers` WHERE `ngmID` = `ispNodeID`) AND ';

    /**
     * The minimum of each store that has a folder: the largest one of its pools,
     * and 0 with no pool.
     *
     * @return array<int, int> by the ID of the store
     */
    public static function values(): array
    {
        return array_map([self::class, '_most'], self::_stores('`ispAttachedStoreID` IS NOT NULL'));
    }

    /**
     * The store that the folder of a pool is attached to.
     *
     * @param int  $poolID   the pool
     * @param bool $isLocked true to read it with a lock, in a transaction
     *
     * @return int|null null for none
     */
    public static function storeOf(int $poolID, bool $isLocked = false): ?int
    {
        $where = '`ispAttachedStoreID` IS NOT NULL AND `snpID` = ?' . ($isLocked ? ' FOR UPDATE' : '');
        foreach (self::_stores($where, $poolID) as $storeID => $store) {
            if ([] !== $store['pools']) {
                return $storeID;
            }
        }
        return null;
    }

    /** Locks a store until the COMMIT. Call it before any other statement. */
    public static function lock(int $storeID): void
    {
        $statement = self::$DB->link()->prepare('SELECT `istID` FROM `imageStores` WHERE `istID` = ? FOR UPDATE');
        $statement->execute([$storeID]);
        $statement->fetchAll();
    }

    /**
     * Sets the minimum of each pool of a store. The caller checked the
     * permission to edit, and holds lock().
     *
     * @param int             $storeID the store
     * @param int             $bytes   the minimum, 0 for none
     * @param array<int, int> $before  the minimum that a pool had before this
     *                                 transaction changed it, by its ID
     *
     * @throws \Exception code 403 for a user who cannot see each node of the
     *                    store, 400 for a store with no pool
     *
     * @return int the minimum that the store had. The same one needs no check of
     *             the nodes: it takes nothing away
     */
    public static function set(int $storeID, int $bytes, array $before = []): int
    {
        $store = self::_locked($storeID);
        $pools = $store['pools'];
        foreach ($before as $poolID => $minFree) {
            $pools[$poolID]['minFree'] = $minFree;
        }
        $old = self::_most(['pools' => $pools]);
        if ($bytes === $old) {
            // A smaller one is from before this rule.
            self::align($storeID);
            return $old;
        }
        foreach ($store['nodes'] as $nodeID) {
            if (!Authorization::objectInScope('storagenode', $nodeID)) {
                throw new \Exception(
                    _('This image store is also used by storage nodes that you cannot see. Ask an administrator to change its minimum of free space.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
        }
        if ([] === $pools) {
            throw new \RuntimeException(
                _('This image store has no storage pool, so FOG cannot keep a minimum for it. Add its folder as a storage pool first.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        foreach ($store['pools'] as $poolID => $pool) {
            self::_write($poolID, $pool['minFree'], $bytes);
        }
        return $old;
    }

    /**
     * Gives each pool of a store the largest minimum of them, so nobody loses
     * protection. The caller holds lock().
     *
     * @param int $storeID the store
     *
     * @return void
     */
    public static function align(int $storeID): void
    {
        $store = self::_locked($storeID);
        $most = self::_most($store);
        $rows = [];
        foreach ($store['pools'] as $poolID => $pool) {
            if (self::_write($poolID, $pool['minFree'], $most)) {
                // No person asked for it, so the audit log says why it changed.
                $rows[] = [
                    'type' => Audit::STORAGENODE_POOL_CHANGED,
                    'subjectType' => 'storagenode',
                    'subjectID' => $pool['node'],
                    'subjectLabel' => StoreNodes::name($pool['node']),
                    'renderable' => 1,
                    'text' => sprintf('pool %d: minFree %d -> %d, the largest of image store %d', $poolID, $pool['minFree'], $most, $storeID)
                ];
            }
        }
        Audit::recordMany($rows);
    }

    /**
     * align() for each store whose pools differ: one from before this rule, or
     * one that got a pool for a folder that was attached already.
     *
     * @return void
     */
    public static function alignAll(): void
    {
        foreach (self::_stores('`ispAttachedStoreID` IS NOT NULL') as $storeID => $store) {
            if (count(array_unique(array_column($store['pools'], 'minFree'))) > 1) {
                self::$DB->retryTransaction(static function () use ($storeID): void {
                    self::lock($storeID);
                    self::align($storeID);
                });
            }
        }
    }

    /** One row of _stores(), with its places and its pools locked. */
    private static function _locked(int $storeID): array
    {
        return self::_stores('`ispAttachedStoreID` = ? FOR UPDATE', $storeID)[$storeID] ?? ['nodes' => [], 'pools' => []];
    }

    /**
     * The stores, each with its nodes and the pools that are attached to it.
     *
     * @param string $where     the end of the statement
     * @param int    ...$values its values
     *
     * @return array<int, array{nodes: array<int, int>, pools: array<int, array{node: int, minFree: int}>}> by the ID of the store
     */
    private static function _stores(string $where, int ...$values): array
    {
        $statement = self::$DB->link()->prepare(self::PLACES . $where);
        $statement->execute($values);
        $stores = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $storeID = (int)$row['ispAttachedStoreID'];
            $nodeID = (int)$row['ispNodeID'];
            $stores[$storeID] = $stores[$storeID] ?? ['nodes' => [], 'pools' => []];
            $stores[$storeID]['nodes'][$nodeID] = $nodeID;
            if (null !== $row['snpID'] && StorePlaces::spelled((string)$row['ispPath']) === StorePlaces::spelled((string)$row['snpFtpPath'])) {
                $stores[$storeID]['pools'][(int)$row['snpID']] = ['node' => $nodeID, 'minFree' => (int)$row['snpMinFree']];
            }
        }
        return $stores;
    }

    /** The largest minimum of the pools of a store, 0 with no pool. */
    private static function _most(array $store): int
    {
        return [] === $store['pools'] ? 0 : max(array_column($store['pools'], 'minFree'));
    }

    /** Stores the minimum of one pool. False when it has that one. */
    private static function _write(int $poolID, int $old, int $new): bool
    {
        if ($old === $new) {
            return false;
        }
        self::$DB->link()->prepare('UPDATE `storageNodePaths` SET `snpMinFree` = ? WHERE `snpID` = ?')->execute([$new, $poolID]);
        return true;
    }
}
