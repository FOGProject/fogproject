<?php
/**
 * The password on one iPXE menu item.
 *
 * PHP version 7.4+
 *
 * @category PxeMenuPassword
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;

/**
 * The password on one iPXE menu item (#2254).
 *
 * An administrator puts a password on a menu item, a submenu or a leaf. A
 * technician at the iPXE menu types it before the item opens. The server
 * checks the password of every protected item on the path to the one asked
 * for, so a protected submenu protects what is inside it.
 *
 * Only the password_hash() of the password is stored, in pxeMenuPasswords.
 * Nothing in this class returns a hash. It is NOT a REST class (it is not in
 * Route::$validClasses), for the same reason as BootPin and APIToken: a
 * generic CRUD route would read or write the hash.
 *
 * LOCKOUT. Wrong passwords are counted per client address, per client MAC and
 * server-wide, with the limits and windows of BootPin. They use the
 * bootPinFailures table under their own keys, which start with 'menupw:'.
 * Wrong menu passwords never pause PIN entry, and wrong PINs never pause menu
 * passwords. The MAC is posted by the client, so it is a convenience and not
 * a control: the address key and the server-wide key are the ones that hold.
 *
 * @category PxeMenuPassword
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PxeMenuPassword extends FOGBase
{
    /**
     * What every lockout key of a menu password starts with, which keeps the
     * counts apart from the PIN counts in the same table. bpfKey is
     * varchar(80); the longest key here is 7 + 3 + 45 = 55.
     *
     * @var string
     */
    const KEY_PREFIX = 'menupw:';
    /**
     * The longest password set() takes, in bytes. bcrypt, the default
     * algorithm, reads no further than 72 bytes, so a longer password would
     * be stored as its first 72 bytes without a word to the administrator.
     *
     * @var int
     */
    const MAX_BYTES = 72;
    /**
     * What verifyPath() answers: every password matched.
     *
     * @var string
     */
    const OK = 'ok';
    /**
     * What verifyPath() answers: a password did not match, and it was counted.
     *
     * @var string
     */
    const WRONG = 'wrong';
    /**
     * What verifyPath() answers: a key is locked, and nothing was looked at.
     *
     * @var string
     */
    const LOCKED = 'locked';
    /**
     * What verifyPath() answers: a password is missing or empty. A slip of
     * the Enter key is not a guess, so it is not counted.
     *
     * @var string
     */
    const BLANK = 'empty';
    /**
     * Sets, or replaces, the password of one menu item.
     *
     * @param int    $menuID   The menu item (pxeMenu.pxeID).
     * @param string $password The password, exactly as typed.
     * @param int    $userID   The administrator who sets it.
     *
     * @return bool False when the password is empty or longer than
     *              MAX_BYTES, when the item does not exist, or when the
     *              write failed. Nothing is audited then.
     */
    public static function set($menuID, $password, $userID)
    {
        $menuID = (int)$menuID;
        $password = (string)$password;
        if ($menuID < 1
            || '' === $password
            || strlen($password) > self::MAX_BYTES
        ) {
            return false;
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            return false;
        }
        $now = self::storageNow();
        $by = (int)$userID > 0 ? (int)$userID : null;
        // A named parameter cannot repeat in one statement, hence the
        // numbered copies. The foreign key refuses an item that is not there.
        $result = self::$DB->query(
            'INSERT INTO `pxeMenuPasswords`'
            . ' (`pmpMenuID`,`pmpHash`,`pmpSetBy`,`pmpSetAt`)'
            . ' VALUES (:menu, :hash, :by, :at)'
            . ' ON DUPLICATE KEY UPDATE `pmpHash` = :hash1,'
            . ' `pmpSetBy` = :by1, `pmpSetAt` = :at1',
            [],
            [
                ':menu' => $menuID,
                ':hash' => $hash,
                ':by' => $by,
                ':at' => $now,
                ':hash1' => $hash,
                ':by1' => $by,
                ':at1' => $now
            ]
        );
        if (false !== $result->error) {
            return false;
        }
        self::audit(
            Audit::IPXEMENU_PASSWORD_SET,
            $menuID,
            'password set',
            ['permission' => 'ipxe.edit']
        );
        return true;
    }
    /**
     * Removes the password of one menu item.
     *
     * @param int $menuID The menu item.
     * @param int $userID The administrator who removes it. The audit row
     *                    records the acting user itself; the argument is the
     *                    pair of set(), so a caller names who did it.
     *
     * @return bool True when the item has no password now. A clear of an
     *              item that had none is true and is not audited.
     */
    public static function clear($menuID, $userID)
    {
        $menuID = (int)$menuID;
        if ($menuID < 1) {
            return false;
        }
        if (!self::has($menuID)) {
            return true;
        }
        $result = self::$DB->query(
            'DELETE FROM `pxeMenuPasswords` WHERE `pmpMenuID` = :menu',
            [],
            [':menu' => $menuID]
        );
        if (false !== $result->error) {
            return false;
        }
        self::audit(
            Audit::IPXEMENU_PASSWORD_CLEARED,
            $menuID,
            sprintf('password removed by user=%d', (int)$userID),
            ['permission' => 'ipxe.edit']
        );
        return true;
    }
    /**
     * Does this menu item have a password?
     *
     * @param int $menuID The menu item.
     *
     * @return bool
     */
    public static function has($menuID)
    {
        return in_array((int)$menuID, self::protectedIds(), true);
    }
    /**
     * Every menu item that has a password.
     *
     * One read for the whole menu. A table that is not there yet (the
     * schema step has not run) reads as no passwords: there are none.
     *
     * @return int[]
     */
    public static function protectedIds()
    {
        $rows = self::$DB
            ->query('SELECT `pmpMenuID` FROM `pxeMenuPasswords`')
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
        $ids = [];
        foreach ((array)$rows as $row) {
            if (is_array($row) && isset($row['pmpMenuID'])) {
                $ids[] = (int)$row['pmpMenuID'];
            }
        }
        return array_values(array_unique($ids));
    }
    /**
     * The lockout keys for one request, apart from the PIN keys.
     *
     * @param string $ip  The client address.
     * @param string $mac The MAC the client posted, may be empty.
     *
     * @return array key => limit, the server-wide key last.
     */
    public static function lockKeys($ip, $mac)
    {
        $keys = [];
        foreach (BootPin::lockKeys($ip, $mac) as $key => $limit) {
            $keys[self::KEY_PREFIX . $key] = $limit;
        }
        return $keys;
    }
    /**
     * Checks the posted passwords of the protected items on one path.
     *
     * 'locked' is answered BEFORE any password is looked at, so a locked key
     * learns nothing about whether its guess was right, and it does not
     * count further. A missing or empty password for any item is 'empty' and
     * is not counted. Any other mismatch is 'wrong', and counts ONE failure
     * for the request against the address, the MAC and the server-wide key,
     * however many of the passwords were wrong. 'ok' is not counted.
     *
     * Every password is checked, with no early exit, so the time taken does
     * not say which level was wrong.
     *
     * @param int[]  $menuIDs   The protected item ids on the path.
     * @param array  $passwords Item id => the password as posted.
     * @param string $ip        The client address.
     * @param string $mac       The MAC the client posted, may be empty.
     * @param string $now       The current storage-zone datetime. Only a test
     *                          passes it.
     *
     * @return array result (OK, WRONG, LOCKED or BLANK) and key (the locked
     *               key for LOCKED, else '').
     */
    public static function verifyPath(
        array $menuIDs,
        array $passwords,
        $ip,
        $mac,
        $now = null
    ) {
        $now = null === $now ? self::storageNow() : (string)$now;
        $keys = self::lockKeys($ip, $mac);
        foreach (array_keys($keys) as $key) {
            if (BootPin::isLocked($key, $now)) {
                return ['result' => self::LOCKED, 'key' => $key];
            }
        }
        $ids = array_values(array_unique(array_map('intval', $menuIDs)));
        foreach ($ids as $id) {
            $given = $passwords[$id] ?? '';
            if (!is_string($given) || '' === $given) {
                return ['result' => self::BLANK, 'key' => ''];
            }
        }
        if (count($ids) < 1) {
            return ['result' => self::OK, 'key' => ''];
        }
        $marks = [];
        $bind = [];
        foreach ($ids as $n => $id) {
            $marks[] = ':id' . $n;
            $bind[':id' . $n] = $id;
        }
        $read = self::$DB->query(
            'SELECT `pmpMenuID`,`pmpHash` FROM `pxeMenuPasswords`'
            . ' WHERE `pmpMenuID` IN (' . implode(',', $marks) . ')',
            [],
            $bind
        );
        // A failed read must not open anything: it is a refusal, and it is
        // not the technician's wrong password, so it is not counted.
        if (false !== $read->error) {
            return ['result' => self::WRONG, 'key' => ''];
        }
        $hashes = [];
        foreach ((array)$read->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
            if (is_array($row) && isset($row['pmpMenuID'], $row['pmpHash'])) {
                $hashes[(int)$row['pmpMenuID']] = (string)$row['pmpHash'];
            }
        }
        // An item whose password was removed since the menu was drawn has
        // nothing to check, and is open.
        $wrong = false;
        foreach ($ids as $id) {
            if (isset($hashes[$id])
                && !password_verify((string)$passwords[$id], $hashes[$id])
            ) {
                $wrong = true;
            }
        }
        if ($wrong) {
            foreach ($keys as $key => $limit) {
                BootPin::recordFailure($key, $limit, $now);
            }
            return ['result' => self::WRONG, 'key' => ''];
        }
        return ['result' => self::OK, 'key' => ''];
    }
    /**
     * Writes one audit row about a menu item password. The password itself
     * is never recorded.
     *
     * @param string $type   An Audit IPXEMENU_* constant.
     * @param int    $menuID The menu item the row is about, 0 for none.
     * @param string $text   What happened, without the password.
     * @param array  $extra  Further Audit::record() fields.
     *
     * @return void
     */
    public static function audit($type, $menuID, $text, array $extra = [])
    {
        $label = '';
        if ((int)$menuID > 0) {
            $item = new PXEMenuOptions((int)$menuID);
            $label = $item->isValid() ? (string)$item->get('name') : '';
        }
        Audit::record(
            $extra + [
                'type' => $type,
                'subjectType' => 'pxemenuoptions',
                'subjectID' => (int)$menuID,
                'subjectLabel' => $label,
                'permission' => '',
                'outcome' => Audit::ALLOWED,
                'text' => $text,
                'affectedCount' => 1,
                'renderable' => 1
            ]
        );
    }
}
