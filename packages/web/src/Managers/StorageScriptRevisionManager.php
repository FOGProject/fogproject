<?php
/**
 * Storage script revision manager class
 *
 * PHP version 7.4+
 *
 * @category StorageScriptRevisionManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Audit\Audit;
use FOG\Base\FOGManagerController;
use FOG\Db\PDODB;

/**
 * Storage script revision manager class
 *
 * The history of the script editor (#2322). A script is named by its root,
 * its file name and the storage group it was written in; every method here
 * takes that triple, so a read never mixes the scripts of two groups. The
 * page decides whether the group may be read at all.
 *
 * @category StorageScriptRevisionManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageScriptRevisionManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'storageScriptRevisions';
    /**
     * How many revisions of one script in one group are kept.
     *
     * @var int
     */
    const KEEP = 50;
    /**
     * The where clause of one script in one group.
     *
     * @var string
     */
    const SCRIPT = '`ssrRoot` = :root AND `ssrName` = :name'
        . ' AND `ssrStorageGroupID` = :grp';
    /**
     * The bound values of one script in one group.
     *
     * @param string $root  The root key.
     * @param string $name  The file name.
     * @param int    $group The storage group id.
     *
     * @return array
     */
    private static function _script($root, $name, $group)
    {
        return [
            ':root' => (string)$root,
            ':name' => (string)$name,
            ':grp' => (int)$group
        ];
    }
    /**
     * Rows of a SELECT, as a list.
     *
     * @param string $sql    The statement.
     * @param array  $params The bound values.
     *
     * @throws \RuntimeException When they could not be read. The code is 503.
     *                           No rows would say that a stored secret is gone.
     *
     * @return array
     */
    private static function _rows($sql, array $params)
    {
        $rows = PDODB::readOrFail(static function () use ($sql, $params) {
            return self::$DB->query($sql, [], $params)
                ->fetch('', 'fetch_all')
                ->get();
        });
        return is_array($rows) ? array_values($rows) : [];
    }
    /**
     * Stores one revision, then keeps only the newest KEEP of that script.
     *
     * The caller records AFTER the write to the node succeeded. A failed
     * insert returns false and prunes nothing.
     *
     * The actor is the signed-in user, and the time is now in the storage
     * zone.
     *
     * @param string $root    The root key.
     * @param string $name    The file name.
     * @param int    $group   The storage group id.
     * @param string $action  baseline, save, create, restore or delete.
     * @param string $content The script bytes, '' for a delete.
     * @param string $hash    The sha256 of the content, '' for a delete.
     *
     * @return bool Whether the row was stored.
     */
    public function record($root, $name, $group, $action, $content, $hash)
    {
        $user = self::$FOGUser->isValid()
            ? trim((string)self::$FOGUser->get('name'))
            : Audit::MACHINE_ACTOR;
        $params = self::_script($root, $name, $group) + [
            ':action' => (string)$action,
            ':hash' => (string)$hash,
            ':content' => (string)$content,
            ':user' => mb_substr($user, 0, 40),
            ':time' => self::storageNow()
        ];
        $result = self::$DB->query(
            'INSERT INTO `storageScriptRevisions` (`ssrRoot`,`ssrName`,'
            . '`ssrStorageGroupID`,`ssrAction`,`ssrHash`,`ssrContent`,'
            . '`ssrCreatedBy`,`ssrCreatedTime`) VALUES (:root,:name,:grp,'
            . ':action,:hash,:content,:user,:time)',
            [],
            $params
        );
        if (false !== $result->error) {
            return false;
        }
        $this->_prune($root, $name, $group);
        return true;
    }
    /**
     * Removes every revision older than the newest KEEP of one script.
     *
     * The 51st newest row is the boundary, and everything at or below its id
     * goes. Two statements, because MySQL refuses LIMIT inside an IN
     * subquery.
     *
     * @param string $root  The root key.
     * @param string $name  The file name.
     * @param int    $group The storage group id.
     *
     * @return void
     */
    private function _prune($root, $name, $group)
    {
        try {
            $rows = self::_rows(
                'SELECT `ssrID` FROM `storageScriptRevisions` WHERE '
                . self::SCRIPT . ' ORDER BY `ssrID` DESC LIMIT 1 OFFSET '
                . self::KEEP,
                self::_script($root, $name, $group)
            );
        } catch (\RuntimeException $e) {
            // The revision is stored. The next one prunes.
            return;
        }
        if (count($rows) < 1) {
            return;
        }
        self::$DB->query(
            'DELETE FROM `storageScriptRevisions` WHERE '
            . self::SCRIPT . ' AND `ssrID` <= :cut',
            [],
            self::_script($root, $name, $group)
                + [':cut' => (int)$rows[0]['ssrID']]
        );
    }
    /**
     * Does this script have any revision in this group?
     *
     * @param string $root  The root key.
     * @param string $name  The file name.
     * @param int    $group The storage group id.
     *
     * @return bool
     */
    public function hasAny($root, $name, $group)
    {
        return count(
            self::_rows(
                'SELECT `ssrID` FROM `storageScriptRevisions` WHERE '
                . self::SCRIPT . ' LIMIT 1',
                self::_script($root, $name, $group)
            )
        ) > 0;
    }
    /**
     * The revisions of one script, newest first, with no content.
     *
     * @param string $root  The root key.
     * @param string $name  The file name.
     * @param int    $group The storage group id.
     *
     * @return array Rows of ssrID, ssrAction, ssrHash, ssrCreatedBy,
     *               ssrCreatedTime.
     */
    public function history($root, $name, $group)
    {
        return self::_rows(
            'SELECT `ssrID`,`ssrAction`,`ssrHash`,`ssrCreatedBy`,'
            . '`ssrCreatedTime` FROM `storageScriptRevisions` WHERE '
            . self::SCRIPT . ' ORDER BY `ssrID` DESC LIMIT ' . self::KEEP,
            self::_script($root, $name, $group)
        );
    }
    /**
     * One revision with its content.
     *
     * @param int $id The revision id.
     *
     * @return array|null The row, null when there is none.
     */
    public function one($id)
    {
        $rows = self::_rows(
            'SELECT `ssrID`,`ssrRoot`,`ssrName`,`ssrStorageGroupID`,'
            . '`ssrAction`,`ssrHash`,`ssrContent`,`ssrCreatedBy`,'
            . '`ssrCreatedTime` FROM `storageScriptRevisions` '
            . 'WHERE `ssrID` = :id',
            [':id' => (int)$id]
        );
        return $rows[0] ?? null;
    }
    /**
     * The ids and hashes a purge would remove, oldest first.
     *
     * The caller writes the audit row from this list BEFORE it calls
     * purge(), so the row names what is deleted.
     *
     * @param string   $root  The root key.
     * @param string   $name  The file name.
     * @param int      $group The storage group id.
     * @param int|null $id    One revision, or null for every one.
     *
     * @return array Rows of ssrID and ssrHash.
     */
    public function purgeTargets($root, $name, $group, $id = null)
    {
        $params = self::_script($root, $name, $group);
        $where = self::SCRIPT;
        if (null !== $id) {
            $where .= ' AND `ssrID` = :id';
            $params[':id'] = (int)$id;
        }
        return self::_rows(
            'SELECT `ssrID`,`ssrHash` FROM `storageScriptRevisions` WHERE '
            . $where . ' ORDER BY `ssrID` ASC',
            $params
        );
    }
    /**
     * Deletes the revisions purgeTargets() listed.
     *
     * Cut to the highest listed id, so a revision written after the list was
     * read, and so after the audit row, is never deleted unrecorded. With
     * $id the delete names that one row.
     *
     * @param string   $root  The root key.
     * @param string   $name  The file name.
     * @param int      $group The storage group id.
     * @param int      $maxId The highest id of the list.
     * @param int|null $id    One revision, or null for every one.
     *
     * @return bool Whether the statement ran.
     */
    public function purge($root, $name, $group, $maxId, $id = null)
    {
        $params = self::_script($root, $name, $group)
            + [':max' => (int)$maxId];
        $where = self::SCRIPT . ' AND `ssrID` <= :max';
        if (null !== $id) {
            $where .= ' AND `ssrID` = :id';
            $params[':id'] = (int)$id;
        }
        $result = self::$DB->query(
            'DELETE FROM `storageScriptRevisions` WHERE ' . $where,
            [],
            $params
        );
        return false === $result->error;
    }
}
