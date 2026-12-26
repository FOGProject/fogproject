<?php
/**
 * Keeps a scheduled and a requested copy of one sync item apart.
 *
 * PHP version 7.4+
 *
 * @category SyncItemLock
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;

/**
 * Named locks of the database for the copies of a sync item (#3848).
 *
 * Several masters can copy one item at the same time, each to its own nodes,
 * and a running copy is known only inside its own process. So each side says
 * what it does with a lock, one for each kind, item and master record:
 *
 *  - scheduled: the pass of the replicator compares or copies the item.
 *  - manual: a Sync now of the item compares or copies.
 *
 * A side first takes its own lock, and then checks that no node record holds
 * the other kind for this item. If one does, it gives its own lock back. When
 * both sides do that at the same moment, both step back and no copy starts.
 *
 * GET_LOCK() needs no right, so a storage node can use it. A lock ends with
 * its connection: a service that dies leaves none. A connection that is lost
 * while a copy runs takes the lock with it, so keep() takes it again.
 *
 * One connection holds many locks here. MySQL before 5.7.5 and MariaDB before
 * 10.0.2 keep only the last one.
 *
 * @category SyncItemLock
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncItemLock extends FOGBase
{
    public const SCHEDULED = 'scheduled';
    public const MANUAL = 'manual';
    /**
     * The start of every lock name.
     */
    private const PREFIX = 'fog_sync_';
    /**
     * The lock function of a test: function (string $op, string[] $names):
     * bool. $op is 'mine' (does this connection hold the lock), 'get',
     * 'release' or 'any' (is one of the names held by anyone). null is the
     * database.
     *
     * @var callable|null
     */
    public static $lockFn = null;
    /**
     * The locks this process holds, or held when the connection was lost.
     *
     * @var array<string, true>
     */
    private static $_held = [];

    /**
     * Takes the lock of one side, unless the other side works on the item.
     *
     * @param string $kind     SCHEDULED or MANUAL.
     * @param int    $itemID   The sync item.
     * @param int    $masterID The master record that copies.
     *
     * @throws \Throwable The database did not answer: no copy may start.
     *
     * @return bool false when the other side works on the item now
     */
    public static function take(string $kind, int $itemID, int $masterID): bool
    {
        self::_revive();
        $name = self::name($kind, $itemID, $masterID);
        $had = isset(self::$_held[$name]);
        // A second GET_LOCK() of one connection would need a second
        // RELEASE_LOCK(), so it asks first. keep() does so too.
        $mine = self::_ask('mine', [$name]);
        if (!$mine && !self::_ask('get', [$name])) {
            return false;
        }
        self::$_held[$name] = true;
        $busy = true;
        try {
            $busy = self::_ask('any', self::_otherNames($kind, $itemID));
        } finally {
            // A lock that was held before stays: a copy of this side runs. One
            // that was lost goes back too, and keep() takes it again.
            if ($busy && !$mine) {
                self::release($kind, $itemID, $masterID);
                if ($had) {
                    self::$_held[$name] = true;
                }
            }
        }
        return !$busy;
    }

    /**
     * Does this process still have a lock that take() gave it? Then the other
     * side stepped back all the time, and nobody has to ask for its locks
     * again: it holds one for a moment each time it looks.
     *
     * @param string $kind     SCHEDULED or MANUAL.
     * @param int    $itemID   The sync item.
     * @param int    $masterID The master record.
     *
     * @throws \Throwable The database did not answer.
     *
     * @return bool
     */
    public static function mine(string $kind, int $itemID, int $masterID): bool
    {
        self::_revive();
        return self::_ask('mine', [self::name($kind, $itemID, $masterID)]);
    }

    /**
     * Gives a lock back. A lock that is not held is no error.
     *
     * @param string $kind     SCHEDULED or MANUAL.
     * @param int    $itemID   The sync item.
     * @param int    $masterID The master record.
     *
     * @return void
     */
    public static function release(string $kind, int $itemID, int $masterID): void
    {
        $name = self::name($kind, $itemID, $masterID);
        if (!isset(self::$_held[$name])) {
            return;
        }
        unset(self::$_held[$name]);
        try {
            self::_ask('release', [$name]);
        } catch (\Throwable $e) {
            // The lock goes with the connection.
            unset($e);
        }
    }

    /**
     * Does this process hold a lock? Then its connection must stay open.
     *
     * @return bool
     */
    public static function holds(): bool
    {
        return [] !== self::$_held;
    }

    /**
     * Takes each held lock again that a lost connection took away. When one
     * is not free now, the next call tries again.
     *
     * @throws \Throwable The database did not answer.
     *
     * @return void
     */
    public static function keep(): void
    {
        self::_revive();
        foreach (array_keys(self::$_held) as $name) {
            self::_ask('mine', [$name]) || self::_ask('get', [$name]);
        }
    }

    /**
     * Opens a new connection when the server ended this one. PDODB::link()
     * hands out the dead one again, and a held lock keeps the service from
     * closing it.
     *
     * @throws \Throwable The database did not answer.
     *
     * @return void
     */
    private static function _revive(): void
    {
        try {
            self::$DB->link()->query('SELECT 1')->fetchAll();
        } catch (\PDOException $e) {
            if (!in_array((int)($e->errorInfo[1] ?? 0), [2006, 2013, 4031], true)) {
                throw $e;
            }
            PDODB::disconnect();
            if (!self::$DB->link()) {
                throw $e;
            }
        }
    }

    /**
     * The name of a lock. The names are server-wide, so the name of the main
     * database is a part. A storage node reads another database, whose name
     * ends in _node.
     *
     * @param string $kind     SCHEDULED or MANUAL.
     * @param int    $itemID   The sync item.
     * @param int    $masterID The master record.
     *
     * @return string
     */
    public static function name(string $kind, int $itemID, int $masterID): string
    {
        $db = (string)self::$DB->dbName();
        // The name of a main database can end in _node too.
        $db = NodeWrites::active() ? NodeReadSchema::mainDb($db) : $db;
        return self::PREFIX . md5("$db|$kind|$itemID|$masterID");
    }

    /**
     * Every name that the other side can hold for an item. All node records
     * count, not only the masters: a node that lost that role can still copy.
     *
     * @param string $kind   The side that asks.
     * @param int    $itemID The sync item.
     *
     * @return string[]
     */
    private static function _otherNames(string $kind, int $itemID): array
    {
        $other = self::MANUAL === $kind ? self::SCHEDULED : self::MANUAL;
        $names = [];
        foreach (self::$DB->link()->query('SELECT `ngmID` FROM `nfsGroupMembers`')->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $names[] = self::name($other, $itemID, (int)$id);
        }
        return $names;
    }

    /**
     * One lock call.
     *
     * @param string   $op    'mine', 'get', 'release' or 'any'.
     * @param string[] $names The lock names: one, or some for 'any'.
     *
     * @return bool
     */
    private static function _ask(string $op, array $names): bool
    {
        if (null !== self::$lockFn) {
            return (bool)(self::$lockFn)($op, $names);
        }
        if (!$names) {
            return false;
        }
        $sql = [
            'mine' => 'SELECT IS_USED_LOCK(?) = CONNECTION_ID()',
            'get' => 'SELECT GET_LOCK(?, 0)',
            'release' => 'SELECT RELEASE_LOCK(?)',
            'any' => 'SELECT ' . implode(' OR ', array_fill(0, count($names), 'IS_USED_LOCK(?) IS NOT NULL')),
        ];
        $st = self::$DB->link()->prepare($sql[$op]);
        $st->execute($names);
        // NULL is an error of GET_LOCK(), and "not held" for the others.
        return 1 === (int)$st->fetchAll(\PDO::FETCH_COLUMN)[0];
    }
}
