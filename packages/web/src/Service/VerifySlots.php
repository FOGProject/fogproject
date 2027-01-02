<?php
/**
 * The cluster-wide limit on image verifications that run at one time.
 *
 * PHP version 7.4+
 *
 * @category VerifySlots
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;

/**
 * Slots for IMAGEVERIFYMAXJOBS (#2429): at most N verifications run at one
 * time, across every storage node.
 *
 * Each machine verifies one image after another, so one machine is never the
 * problem. The cluster is: every node starts its scheduled re-read at the same
 * minute, and all of them read the same NAS. A slot is a named lock of the
 * database, `fog_imageverify_slot_<md5 of the main database>_<i>` for i in
 * 1..N, taken with GET_LOCK() and no wait. The database is the one thing every node already shares, and a
 * lock needs no schema.
 *
 * A lock is released when its connection ends, so a crashed service leaves no
 * slot taken. A silent reconnect of a live service also drops its lock. Then
 * another node may take that slot while this one still reads: the cap is soft
 * and never unsafe, because a slot guards load, not data.
 *
 * Each service holds at most ONE lock at a time, and acquire() is called only
 * when it holds none. This is deliberate. MySQL before 5.7.5 and MariaDB before
 * 10.0.2 release the lock a connection holds when it calls GET_LOCK() again, so
 * a service that held two would lose the first without a sign.
 *
 * The lock calls go through a static callable, so a test needs no database.
 *
 * @category VerifySlots
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class VerifySlots extends FOGBase
{
    /**
     * What acquire() returns when the cap is off: nothing is locked, and
     * release() ignores it. Not a lock name.
     *
     * @var string
     */
    const UNCAPPED = '-';
    /**
     * The start of every slot's lock name.
     *
     * @var string
     */
    const PREFIX = 'fog_imageverify_slot_';
    /**
     * The lock function: function (string $op, string $name): bool. $op is
     * 'get' (take the lock without waiting) or 'release'. null is the
     * database. A test replaces it.
     *
     * @var callable|null
     */
    public static $lockFn = null;
    /**
     * Takes a free slot.
     *
     * @param int $max IMAGEVERIFYMAXJOBS; 0 or less means no cap.
     *
     * @return string|null The lock name to give to release(), UNCAPPED when
     *                     the cap is off, or null when every slot is taken.
     */
    public static function acquire($max)
    {
        $max = (int)$max;
        if ($max < 1) {
            return self::UNCAPPED;
        }
        $start = self::_prefix();
        for ($i = 1; $i <= $max; $i++) {
            $name = $start . $i;
            if (self::_lock('get', $name)) {
                return $name;
            }
        }
        return null;
    }
    /**
     * Gives a slot back.
     *
     * @param string|null $name What acquire() returned.
     *
     * @return void
     */
    public static function release($name)
    {
        if (null === $name || self::UNCAPPED === $name) {
            return;
        }
        self::_lock('release', (string)$name);
    }
    /**
     * The start of the names for this FOG: a lock name counts for the whole
     * database server. A storage node reads another database, whose name ends
     * in _node, so it takes the name of the main one.
     *
     * @return string
     */
    private static function _prefix(): string
    {
        $db = (string)self::$DB->dbName();
        $db = NodeWrites::active() ? NodeReadSchema::mainDb($db) : $db;
        return self::PREFIX . md5($db) . '_';
    }
    /**
     * One lock call.
     *
     * @param string $op   'get' or 'release'.
     * @param string $name The lock name.
     *
     * @return bool True when the lock was taken (get) or released.
     */
    private static function _lock($op, $name)
    {
        if (null !== self::$lockFn) {
            return (bool)(self::$lockFn)($op, $name);
        }
        $sql = 'get' === $op
            ? 'SELECT GET_LOCK(?, 0)'
            : 'SELECT RELEASE_LOCK(?)';
        $st = self::$DB->link()->prepare($sql);
        $st->execute([$name]);
        // GET_LOCK() answers 1 for taken, 0 for held elsewhere, NULL for an
        // error. Only 1 is a slot.
        return 1 === (int)$st->fetchColumn();
    }
}
