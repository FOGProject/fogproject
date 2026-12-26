<?php
/**
 * No Sync now request, and every item lock is free (#3848).
 *
 * For a test that runs the real SyncReplicator on a stub of FOGService, with
 * no database. The looks for a request and the item locks then do nothing,
 * and the pass is the one that the test wants to see. tests/sync-now-service.
 * test.php and tests/sync-item-lock-db.test.php test the real ones.
 *
 * Include it before the first call of the replicator.
 */

namespace FOG\NoSyncNow;

class Requests
{
    /**
     * @param int[] $masterIDs The master records.
     *
     * @return array
     */
    public static function take(array $masterIDs): array
    {
        return [];
    }
}

class Locks
{
    public const SCHEDULED = 'scheduled';
    public const MANUAL = 'manual';

    public static function take(string $kind, int $itemID, int $masterID): bool
    {
        return true;
    }

    public static function release(string $kind, int $itemID, int $masterID): void
    {
    }

    public static function keep(): void
    {
    }

    public static function holds(): bool
    {
        return false;
    }
}

class_alias(Requests::class, 'FOG\\Util\\SyncNow');
class_alias(Locks::class, 'FOG\\Service\\SyncItemLock');
