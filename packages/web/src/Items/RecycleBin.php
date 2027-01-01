<?php
/**
 * Snapshot storage for Recently Deleted.
 *
 * PHP version 7.4+
 *
 * @category RecycleBin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;
use FOG\Net\NetworkScopes;
use FOG\Service\NodeWrites;
use FOG\Util\FosScriptStore;
use FOG\Util\StoragePools;
use FOG\Webhook\EntityEvents;

/**
 * The Recently Deleted bin for iPXE menu items and printers.
 *
 * A delete path calls captureMenus() BEFORE the rows go. It copies the
 * pxeMenu row, its network scopes and its password hash into one
 * deletedObjects row, as JSON. restore() writes them back with the original
 * id. purge() removes one snapshot for good, and the retention registry
 * (Retention::coreRegistry(), FOG_RECYCLEBIN_RETENTION_DAYS) removes old
 * ones. Nothing else reads the table: the boot menu and every list read
 * pxeMenu, so a deleted item is gone for them as before.
 *
 * Raw SQL, like PxeMenuPassword, because deletedObjects is not a REST class
 * (it is not in Route::$validClasses): a generic CRUD route would hand out
 * the password hash inside a snapshot. The hash is never returned by
 * listMenus(), never rendered and never sent to the browser. The list says
 * only whether a password and networks were set.
 *
 * Not captured: an entry that a registration profile owns (the profile
 * makes it again, also when the profile is restored), the rollback of a
 * failed clone, and a schema step.
 *
 * @category RecycleBin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RecycleBin extends FOGBase
{
    /**
     * The deletedObjects.doType of an iPXE menu item. It is the Route class
     * name, so another kind of object can use the same table later.
     *
     * @var string
     */
    const TYPE_MENU = 'pxemenuoptions';

    /** The deletedObjects.doType of a managed printer. */
    const TYPE_PRINTER = 'printer';

    const TYPE_HOST = 'host';

    /**
     * The code of the exception of itemNeedingAt() on a storage node whose
     * database views an older main server made (#3834). The user must update
     * that server, so the caller can say so.
     *
     * @var int
     */
    const OLD_VIEWS = 3834;

    /**
     * The permission node and display name for each supported type.
     *
     * @return array
     */
    public static function types()
    {
        $types = [];
        foreach (RecyclePolicy::activeTypes() as $class => $entry) {
            $types[$class] = ['class' => $class, 'node' => $entry['node'], 'label' => $entry['label']];
        }
        return $types;
    }

    /**
     * The generic snapshots captured before DELETEMASS_API, waiting for the
     * rows of the final cascade map: type => root id => pending snapshot.
     *
     * @var array
     */
    private static $_pending = [];
    /**
     * The entries captureDependents() stored, for holdFiles(): type =>
     * root id => deletedObjects id.
     *
     * @var array
     */
    private static $_stored = [];
    /**
     * The MySQL error for a table that does not exist.
     *
     * @var int
     */
    const TABLE_MISSING = 1146;
    /**
     * Copies menu items into the bin. Call it BEFORE the rows are deleted.
     *
     * An id with no row is skipped. When a read or the write fails, the
     * copies made so far are removed and an exception is thrown, so the
     * caller must not delete: an item with no copy would be lost, and an
     * item with a password and no hash copy would come back unprotected.
     *
     * @param int[] $menuIDs The pxeMenu.pxeID values about to be deleted.
     *
     * @throws \Exception When a copy could not be made.
     *
     * @return int[] The deletedObjects ids written, for discard().
     */
    public static function captureMenus(array $menuIDs)
    {
        $ids = [];
        foreach ($menuIDs as $id) {
            if ((int)$id > 0) {
                $ids[(int)$id] = (int)$id;
            }
        }
        $written = [];
        try {
            foreach ($ids as $id) {
                $doID = self::_captureOne($id);
                if ($doID > 0) {
                    $written[] = $doID;
                }
            }
        } catch (\Exception $e) {
            self::discard($written);
            throw $e;
        }
        return $written;
    }
    /**
     * Copies one menu item into the bin.
     *
     * @param int $id The pxeMenu.pxeID.
     *
     * @throws \Exception When a read or the write failed.
     *
     * @return int The deletedObjects id, 0 when the item does not exist.
     */
    private static function _captureOne($id)
    {
        $fail = _('Unable to keep a copy in Deleted Menu Items, so nothing was deleted.');
        $rows = self::_rows(
            'SELECT * FROM `pxeMenu` WHERE `pxeID` = :id',
            [':id' => $id]
        );
        if (null === $rows) {
            throw new \Exception($fail);
        }
        if (!isset($rows[0]) || !is_array($rows[0])) {
            return 0;
        }
        $row = $rows[0];
        // A missing table reads as no scopes and no password: there are none.
        $scopeRows = self::_rows(
            'SELECT `pmsScopeID` FROM `pxeMenuScopes`'
            . ' WHERE `pmsMenuID` = :id ORDER BY `pmsScopeID`',
            [':id' => $id],
            true
        );
        $passRows = self::_rows(
            'SELECT `pmpHash`,`pmpSetBy`,`pmpSetAt` FROM `pxeMenuPasswords`'
            . ' WHERE `pmpMenuID` = :id',
            [':id' => $id],
            true
        );
        if (null === $scopeRows || null === $passRows) {
            throw new \Exception($fail);
        }
        $scopes = [];
        foreach ($scopeRows as $scope) {
            $scopes[] = (int)$scope['pmsScopeID'];
        }
        $password = null;
        if (isset($passRows[0]) && is_array($passRows[0])) {
            $password = [
                'hash' => (string)$passRows[0]['pmpHash'],
                'setBy' => null === $passRows[0]['pmpSetBy']
                    ? null
                    : (int)$passRows[0]['pmpSetBy'],
                'setAt' => null === $passRows[0]['pmpSetAt']
                    ? null
                    : (string)$passRows[0]['pmpSetAt']
            ];
        }
        $json = json_encode(
            ['row' => $row, 'scopes' => $scopes, 'password' => $password]
        );
        if (!is_string($json)) {
            throw new \Exception($fail);
        }
        $result = self::_store(self::TYPE_MENU, $id, (string)($row['pxeName'] ?? ''), $json);
        if (false !== $result->error) {
            throw new \Exception($fail);
        }
        return (int)self::$DB->insertId();
    }

    /**
     * Captures a locked root and its dependencies on the delete connection.
     */
    public static function capture($type, array $row)
    {
        if (self::TYPE_PRINTER === $type) {
            self::capturePrinter($row);
            return;
        }
        if (RecyclePolicy::isGeneric($type)) {
            $entry = RecyclePolicy::registry()[$type];
            self::$_pending[$type][(int)$row[$entry['key']]] = RowSnapshot::captureRoot($type, $entry, $row);
            return;
        }
        if (self::TYPE_HOST === $type) {
            $id = (int)$row['hostID'];
            $name = $row['hostName'];
            $snapshot = HostSnapshot::capture($row);
        } else {
            $id = (int)$row['pxeID'];
            $name = $row['pxeName'];
            $tables = RowSnapshot::captureTables(
                $id,
                ['pxeMenuScopes' => 'pmsMenuID', 'pxeMenuPasswords' => 'pmpMenuID']
            );
            $snapshot = RowSnapshot::encode('pxeMenu', $row, $tables);
        }
        self::_store($type, $id, $name, RowSnapshot::captureExtensions($type, $id, $snapshot));
    }

    /**
     * Completes the generic snapshots with the rows of the final cascade
     * map, and stores them. The delete calls it after DELETEMASS_API and
     * before the dependent rows go. A type with its own policy has nothing
     * to add.
     *
     * @param string $type the type
     * @param array  $ids  the ids the delete removes
     * @param array  $map  the cascade map after DELETEMASS_API
     *
     * @throws \Exception when a copy cannot be made: nothing is deleted
     *
     * @return void
     */
    public static function captureDependents($type, array $ids, array $map)
    {
        if (!RecyclePolicy::isGeneric($type)) {
            return;
        }
        // Only this delete's roots: a delete that a guard refused after
        // its capture leaves its roots behind, and they must not ride along.
        $pending = array_intersect_key(
            self::$_pending[$type] ?? [],
            array_flip(array_map('intval', $ids))
        );
        unset(self::$_pending[$type]);
        self::$_stored[$type] = [];
        $entry = RecyclePolicy::registry()[$type];
        foreach (RowSnapshot::captureMap($entry, $pending, $ids, $map) as $id => $json) {
            $name = (string)($pending[$id]['row'][$entry['name']] ?? '');
            $scriptRefs = [];
            if ('image' === $type) {
                $scriptRefs = \FOG\Util\ImagePostDownloadScripts::assignments((int)$id);
                if ($scriptRefs) {
                    \FOG\Util\ImagePostDownloadScripts::lockOwners(array_column($scriptRefs, 'ownerGroupID'));
                    $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                    unset($snapshot['tables']['imagePostDownloadScripts'], $snapshot['edges']['imagePostDownloadScripts']);
                    $snapshot['imagePostDownloadScripts'] = $scriptRefs;
                    $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
                }
            }
            // Read back from the copy, so the two cannot differ (#3781).
            $place = isset(RecyclePolicy::HELD_FILES[$type]) ? self::filePlace($type, json_decode($json, true)) : null;
            if (false !== self::_store($type, $id, $name, $json, $place)->error) {
                throw new \PDOException('Unable to store the Recently Deleted copy');
            }
            // The entry that holds this object's file deletes (#3158).
            self::$_stored[$type][(int)$id] = (int)self::$DB->insertId();
            if ($scriptRefs) {
                \FOG\Util\ImagePostDownloadScripts::archiveReferences(self::$_stored[$type][(int)$id], $scriptRefs);
            }
        }
    }

    /**
     * Queues the file deletes of the image or snapin rows a delete removes,
     * held by their Recently Deleted entries (#3158). The delete calls it in
     * its transaction, after captureDependents() and before the storage
     * group links go. A row with no path queues nothing: a snapin with no
     * file. A path that would leave the storage folder or is too long, or a
     * write that fails, refuses the whole delete.
     *
     * @param string $type the type
     * @param array  $rows the locked root rows
     *
     * @throws \RuntimeException when a row has no entry: nothing is deleted
     *
     * @return void
     */
    public static function holdFiles($type, array $rows)
    {
        $spec = RecyclePolicy::HELD_FILES[$type] ?? null;
        $stored = self::$_stored[$type] ?? [];
        unset(self::$_stored[$type]);
        if (null === $spec) {
            return;
        }
        $key = RecyclePolicy::registry()[$type]['key'];
        list($table, $owner, $group) = $spec['groups'];
        foreach ($rows as $row) {
            $id = (int)$row[$key];
            $doID = (int)($stored[$id] ?? 0);
            if ($doID < 1) {
                throw new \RuntimeException(_('The files could not be kept in Recently Deleted, so nothing was deleted.'));
            }
            // An object can be stored with a slash in front.
            $path = trim((string)($row[$spec['path']] ?? ''), "/ \t\n\r");
            if ('' === $path) {
                continue;
            }
            $groups = RowSnapshot::rows(
                'SELECT DISTINCT `' . $group . '` AS `g` FROM `' . $table . '` WHERE `' . $owner . '` = :id',
                [':id' => $id]
            );
            // No row means the lowest group, as for the object itself.
            $groups = $groups ?: RowSnapshot::rows('SELECT MIN(`ngID`) AS `g` FROM `nfsGroups` HAVING `g` > 0');
            foreach ($groups as $g) {
                try {
                    FileDeleteQueue::queueHeld($spec['pathtype'], $path, (int)$g['g'], $doID, 'image' === $type ? $id : 0);
                } catch (\PDOException $e) {
                    throw $e;
                } catch (\Exception $e) {
                    // The path is refused. Many items can be selected. The page
                    // writes the answer as text, so the name is not escaped.
                    throw new \Exception(
                        $row[RecyclePolicy::registry()[$type]['name']] . ': ' . $e->getMessage()
                    );
                }
            }
        }
    }

    /**
     * Finds an entry that needs a folder or a file at a node's location: a
     * restore of it would come back without its files. For an image also a
     * folder in it. FOGFileDeleter asks this before it deletes, as it asks
     * Image::folderUsedAt() and Snapin::fileNamedByOtherAt() for the live
     * ones, with the same rule for the place. Image::keptCopyInside() asks it
     * for a delete and for a capture, and Image::deletedImageRefusal() before
     * anything writes into an image folder (#3781). It reads the entries: one
     * deleted without its files has no row in the delete queue.
     *
     * One pass of the deleter asks for each row and node, so $read keeps what
     * each entry needs, and no copy is read twice. An answer that keeps the
     * files can come from it. Before the answer that nothing needs them, the
     * list of entries is read again, with the copy of each entry that is not
     * in $read. A copy of an image or a snapin never changes, so none is
     * missed.
     *
     * The place of an entry can be unknown: its copy was damaged before FOG
     * kept the place in columns. A delete must stop then, as it cannot be
     * undone. A capture must not: one such entry would stop every capture on
     * the server (#3781).
     *
     * @param string $type     image or snapin
     * @param string $path     the path the delete would remove
     * @param int    $groupId  the node's group
     * @param string $ip       the node's address
     * @param string $nodePath the node's path for the type
     * @param array  $read     what the pass read so far, by type
     * @param bool   $skipLost true to log an entry whose place is unknown and
     *                         go on. Never for a delete
     *
     * @throws \Exception when the entries cannot be read, or the place of one
     *                    is unknown without $skipLost, so the caller keeps
     *                    the files
     *
     * @return array|null ['id' => int, 'name' => string] of the first entry,
     *                    or null
     */
    public static function itemNeedingAt(
        string $type,
        string $path,
        int $groupId,
        string $ip,
        string $nodePath,
        array &$read = [],
        bool $skipLost = false
    ): ?array {
        $path = StorageNode::plainPath($path);
        $read += [$type => []];
        $found = self::_needing($read[$type], $type, $path, [$groupId, $ip, $nodePath]);
        if (null !== $found) {
            return $found;
        }
        self::_readNeeds($type, $read[$type], $skipLost);
        return self::_needing($read[$type], $type, $path, [$groupId, $ip, $nodePath]);
    }

    /**
     * Whether an entry needs the path at any location. A caller with many
     * places asks this first (#3834): most paths are in no entry, and then
     * itemNeedingAt() has nothing to find at any of them. The list of entries
     * is read again each time.
     *
     * @param string $type     image or snapin
     * @param string $path     the path, as for itemNeedingAt()
     * @param array  $read     as for itemNeedingAt()
     * @param bool   $skipLost as for itemNeedingAt()
     *
     * @throws \Exception as itemNeedingAt() does
     *
     * @return bool
     */
    public static function itemNeedsPath(string $type, string $path, array &$read, bool $skipLost): bool
    {
        $read += [$type => []];
        self::_readNeeds($type, $read[$type], $skipLost);
        return null !== self::_needing($read[$type], $type, StorageNode::plainPath($path), null);
    }

    /**
     * Finds an entry that can need a folder or a file through any storage node
     * (#4176). FOGFileDeleter asks this after itemNeedingAt(), as it asks
     * Image::pathOverlap() and Snapin::fileNamedAnywhere() for the live ones,
     * with the same rule for the path. For an image also a folder around it.
     *
     * @param string $type image or snapin
     * @param string $path the path the delete would remove
     * @param array  $read as for itemNeedingAt()
     *
     * @throws \Exception as itemNeedingAt() does without $skipLost
     *
     * @return array|null ['id' => int, 'name' => string, 'path' => string, as
     *                    stored] of the first entry, or null
     */
    public static function itemOverlapping(string $type, string $path, array &$read): ?array
    {
        $path = StorageNode::plainPath($path);
        $read += [$type => []];
        self::_readNeeds($type, $read[$type], false);
        foreach ($read[$type] as $need) {
            if ('image' === $type ? Image::isOverlap($path, $need['path']) : $path === $need['path']) {
                return ['id' => $need['id'], 'name' => $need['name'], 'path' => $need['stored']];
            }
        }
        return null;
    }

    /**
     * Each image in Recently Deleted, with the place of its files (#4177).
     *
     * @param array $read as for itemNeedingAt()
     *
     * @throws \Exception as itemNeedingAt() does without $skipLost
     *
     * @return array[] each 'id', 'name', 'path' (as plainPath()), 'stored' and
     *                 'groups' (IDs, also of groups that are gone)
     */
    public static function images(array &$read): array
    {
        $read += ['image' => []];
        self::_readNeeds('image', $read['image'], false);
        return array_values($read['image']);
    }

    /**
     * The objects of a type that came back from Recently Deleted since a time
     * (#3781). The audit log says so: a restore that cannot write its row there
     * restores nothing (_auditGeneric()).
     *
     * @param string $type  a generic type, such as image
     * @param string $since a time as FOG stores it
     *
     * @throws \PDOException when the read fails
     *
     * @return array object ID => 1
     */
    public static function restoredSince(string $type, string $since): array
    {
        $rows = self::$DB->link()->prepare(
            'SELECT `alSubjectID`, 1 FROM `auditLog` WHERE `alType` = ? AND `alCreatedTime` >= ?'
        );
        $rows->execute([$type . '.restored', $since]);
        return $rows->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /**
     * The first of these entries that needs the path at the node's location.
     *
     * @param array      $needs as _readNeeds() makes it
     * @param string     $type  image or snapin
     * @param string     $path  the path, as plainPath() gives it
     * @param array|null $place [int group ID, string address, string path] of
     *                          the node; null for any location
     *
     * @return array|null ['id' => int, 'name' => string]
     */
    private static function _needing(array $needs, string $type, string $path, ?array $place): ?array
    {
        $here = $known = null;
        // A copy that a capture kept beside an image is that of the ID in its
        // name; with no ID it goes by the path. As in Image::folderUsedAt()
        // (#3494).
        $copy = 'image' === $type
            ? Image::keptName($path, (string)substr($path, 0, (int)strripos($path, Image::ASIDE)))
            : null;
        foreach ($needs as $need) {
            if ($copy && $copy['image'] > 0 && $copy['image'] === $need['id']) {
                return ['id' => $need['id'], 'name' => $need['name']];
            }
            if ($need['path'] !== $path
                && ('image' !== $type
                    || (0 !== strpos($need['path'], $path . '/')
                        && (!$copy || $copy['image'] > 0 || null === Image::keptName($path, $need['path']))))
            ) {
                continue;
            }
            if (null === $place) {
                return ['id' => $need['id'], 'name' => $need['name']];
            }
            if (null === $here) {
                $here = StorageNode::groupsAt($type, ...$place);
                $known = array_map(
                    'intval',
                    self::$DB->link()->query('SELECT `ngID` FROM `nfsGroups` ORDER BY `ngID`')->fetchAll(\PDO::FETCH_COLUMN)
                );
            }
            // A restore leaves out a group that is gone. With none left, the
            // object uses the lowest group.
            $groups = array_intersect($known, $need['groups']) ?: array_slice($known, 0, 1);
            if (array_intersect($groups, $here)) {
                return ['id' => $need['id'], 'name' => $need['name']];
            }
        }
        return null;
    }

    /**
     * What a message calls an entry. On a storage node the name is empty: the
     * database view hides it (NodeReadSchema::MASK).
     *
     * @param array $entry its `doID`, `doName` and `doDeletedAt`
     *
     * @return string
     */
    public static function entryLabel(array $entry): string
    {
        $name = (string)$entry['doName'];
        return '' !== $name ? $name : sprintf(_('ID %1$s, deleted %2$s'), $entry['doID'], $entry['doDeletedAt']);
    }

    /**
     * Brings $needs up to date with the entries of a type. It reads every
     * entry's key, and the place of the new ones only. The keys are compared,
     * not the highest one: two deletes can commit in the other order than
     * their ids.
     *
     * The place comes from its columns, so a damaged copy does not matter.
     * The copy is read only when they do not have it (#3781), one at a time:
     * it can be large.
     *
     * @param string $type     image or snapin
     * @param array  $needs    entry key => [id, name, path, stored, groups]
     * @param bool   $skipLost see itemNeedingAt(). The entry is not put in
     *                         $needs, so a delete with the same $needs stops
     *
     * @throws \Exception when the entries cannot be read, with the code
     *                    OLD_VIEWS when the views of a storage node are too
     *                    old, or the place of one is unknown without $skipLost
     *
     * @return void
     */
    private static function _readNeeds(string $type, array &$needs, bool $skipLost): void
    {
        static $logged = [];
        // A storage node reads a view. One that an older main server made has
        // no snapin, or no place of the files, and that reads as "nothing
        // needs them". It has no marker either, so this read fails there.
        $list = static function (string $marker) use ($type): array {
            $keys = self::$DB->link()->prepare(
                'SELECT CONCAT(`doID`, \' \', `doDeletedAt`), `doID`' . $marker
                . ' FROM `deletedObjects` WHERE `doType` = ? ORDER BY `doID`'
            );
            $keys->execute([$type]);
            return array_column($keys->fetchAll(\PDO::FETCH_NUM), 1, 0);
        };
        // The name of the database tells it too: the database user of a
        // storage node can have any name.
        $db = (string)self::$DB->dbName();
        $onNode = NodeWrites::active() || NodeReadSchema::mainDb($db) !== $db;
        try {
            $now = $list($onNode ? ', `' . NodeReadSchema::PLACES . '`' : '');
        } catch (\PDOException $e) {
            $code = $onNode ? (int)($e->errorInfo[1] ?? 0) : 0;
            // No such column, no such table, a view that is not valid.
            if (!in_array($code, [1054, 1146, 1356], true)) {
                throw $e;
            }
            // The table itself has every entry, and no marker: PDODB reads the
            // main database when there is no node database, and the name of a
            // main database can end like one of a node.
            $isTable = 1054 === $code && 'BASE TABLE' === self::$DB->link()->query(
                'SELECT `TABLE_TYPE` FROM `information_schema`.`TABLES`'
                . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'deletedObjects'"
            )->fetchColumn();
            if (!$isTable) {
                throw new \RuntimeException('The database views of this storage node are too old', self::OLD_VIEWS, $e);
            }
            $now = $list('');
        }
        $needs = array_intersect_key($needs, $now);
        // The place of all new entries at once: a pass asks this often.
        $entries = [];
        foreach (array_chunk(array_diff_key($now, $needs), 500) as $ids) {
            $places = self::$DB->link()->prepare(
                'SELECT `doID`, `doType`, `doObjectID`, `doName`, `doDeletedAt`, `doFilePath`, `doFileGroups`,'
                . ' `doFilePath` IS NOT NULL AND JSON_VALID(`doFileGroups`) AS `placed`'
                . ' FROM `deletedObjects` WHERE `doID` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $places->execute($ids);
            $entries += $places->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        }
        $copy = self::$DB->link()->prepare('SELECT `doSnapshot` FROM `deletedObjects` WHERE `doID` = ?');
        foreach (array_diff_key($now, $needs) as $key => $id) {
            $entry = $entries[$id] ?? null;
            // Gone since: the caller reads the live objects again. The type
            // is compared exactly: the column matches 'IMAGE' to 'image'.
            if (!$entry || $type !== $entry['doType']) {
                continue;
            }
            if ($entry['placed']) {
                $groups = json_decode((string)$entry['doFileGroups'], true);
                $place = is_array($groups)
                    ? ['path' => (string)$entry['doFilePath'], 'groups' => array_map('intval', $groups)]
                    : null;
            } else {
                $copy->execute([$id]);
                $snapshot = $copy->fetchColumn();
                $copy->closeCursor();
                if (false === $snapshot) {
                    continue;
                }
                $place = self::filePlace($type, json_decode((string)$snapshot, true));
            }
            if (null === $place) {
                if (!$skipLost) {
                    throw new \RuntimeException(
                        sprintf(
                            _('The copy of %s in Recently Deleted cannot be read. To end this, open Recently Deleted and delete that entry for good.'),
                            self::entryLabel(['doID' => $id] + $entry)
                        )
                    );
                }
                if (!isset($logged[$key])) {
                    $logged[$key] = true;
                    self::logFault(
                        sprintf(
                            'The copy of the %s %s (id %d) in Recently Deleted cannot be read, so FOG does not know its'
                            . ' folder. A capture can replace its files. To end this message, delete it there for good.',
                            $type,
                            $entry['doName'],
                            $entry['doObjectID']
                        )
                    );
                }
                continue;
            }
            $needs[$key] = [
                'id' => (int)$entry['doObjectID'],
                'name' => (string)$entry['doName'],
                'path' => StorageNode::plainPath($place['path']),
                'stored' => (string)$place['path'],
                'groups' => $place['groups']
            ];
        }
    }

    /**
     * Where the files of a saved image or snapin are. The delete and the
     * step gh3781-deleted-file-place store it in `doFilePath` and
     * `doFileGroups`. The path stays as the item's row has it: PHP versions
     * differ in how they lowercase some letters, so a stored
     * StorageNode::plainPath() can stop matching after a PHP upgrade.
     *
     * @param string $type     a type of RecyclePolicy::HELD_FILES
     * @param mixed  $snapshot the decoded copy
     *
     * @return array|null ['path' => string, 'groups' => int[]]; null when the
     *                    copy does not say
     */
    public static function filePlace(string $type, $snapshot): ?array
    {
        $spec = RecyclePolicy::HELD_FILES[$type];
        list($table, , $group) = $spec['groups'];
        // Not an empty path: that would say that the item has no files.
        if (!isset($snapshot['root']['row'][$spec['path']])) {
            return null;
        }
        return [
            'path' => (string)$snapshot['root']['row'][$spec['path']],
            'groups' => array_map('intval', array_column((array)($snapshot['tables'][$table] ?? []), $group))
        ];
    }

    /**
     * Ends the hold of an entry on its file deletes (#3158). A restore
     * cancels the queued rows, so the files stay. A purge releases them, so
     * FOGFileDeleter deletes the files. The foreign key releases them too
     * when the entry goes; this also covers a server without it. Runs in the
     * caller's transaction, before the entry is deleted.
     *
     * @param int  $doID    the deletedObjects id
     * @param bool $restore whether the object is restored
     *
     * @return int the rows canceled or released
     */
    private static function _endHold($doID, $restore)
    {
        if ($restore) {
            $states = array_values(array_map('intval', (array)self::getQueuedStates()));
            $states[] = (int)self::getProgressState();
            $bind = [':id' => (int)$doID, ':canceled' => (int)self::getCancelledState(), ':now' => self::storageNow()];
            foreach ($states as $i => $state) {
                $bind[':s' . $i] = $state;
            }
            self::$DB->query(
                'UPDATE `fileDeleteQueue` SET `fdqState` = :canceled, `fdqCompletedDate` = :now'
                . ' WHERE `fdqHoldDoID` = :id AND `fdqState` IN ('
                . implode(',', array_map(static function ($i) {
                    return ':s' . $i;
                }, array_keys($states)))
                . ')',
                [],
                $bind
            );
            $ended = self::$DB->affectedRows();
            $query = self::$DB->link()->prepare(
                'DELETE t FROM fileDeleteTargets t JOIN fileDeleteQueue q ON q.fdqID = t.fdtQueueID'
                . ' WHERE q.fdqHoldDoID = ? AND q.fdqState = ?'
            );
            $query->execute([(int)$doID, (int)self::getCancelledState()]);
            return $ended;
        } else {
            self::$DB->query(
                'UPDATE `fileDeleteQueue` SET `fdqHoldDoID` = NULL WHERE `fdqHoldDoID` = :id',
                [],
                [':id' => (int)$doID]
            );
        }
        return self::$DB->affectedRows();
    }

    /** Records deletion only after the root and its dependencies are gone. */
    public static function recordCapturedDelete($type, $id, $name)
    {
        if (RecyclePolicy::isGeneric($type)) {
            self::_auditGeneric($type, 'deleted', $id, $name);
            return;
        }
        if (self::TYPE_MENU === $type) {
            self::_auditMenu(Audit::IPXEMENU_DELETED, $id, $name, 'delete', 'moved to Recently Deleted');
            return;
        }
        if (self::TYPE_HOST === $type) {
            self::_auditHost('deleted', $id, $name, 'delete');
            self::logHistory(
                sprintf('Host ID: %d Name: %s has been successfully destroyed.', $id, $name),
                [
                    'type' => History::TYPE_DELETE,
                    'subjectType' => 'host',
                    'subjectID' => $id,
                    'subjectLabel' => $name
                ]
            );
        }
    }

    /**
     * Restores or purges the entry a caller selected.
     *
     * Two restores that touch the same rows (a user and their provider) can
     * lock them in opposite orders. InnoDB then ends one of them (1213), and
     * MariaDB can refuse a row that changed since it was read (1020). Both
     * roll back everything, so the restore starts again, up to four runs. A
     * short random wait keeps two of them from meeting again (#3658).
     * Everything a restore writes is in its transaction, so nothing happens
     * twice. Inside a caller's transaction the caller's own work is gone
     * too, so the error goes to the caller.
     *
     * @param int  $id      the deletedObjects id
     * @param bool $restore whether to restore the object
     *
     * @throws \RuntimeException 409 when the last run lost too
     *
     * @return array what the restore skipped, cleared or pointed back
     */
    public static function changeObject($id, $restore)
    {
        $runs = $restore && !self::$DB->hasActiveTransaction() ? 4 : 0;
        do {
            try {
                return self::_changeOnce($id, $restore);
            } catch (\PDOException $e) {
                if (!$runs || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1020], true)) {
                    throw $e;
                }
            }
            if ($runs > 1) {
                usleep(random_int(20000, 150000));
            }
        } while (--$runs);
        throw new \RuntimeException(
            _('Nothing was restored, because another change to the same items ran at the same time. Try again.'),
            409,
            $e
        );
    }

    /** Dispatches a shared-grid action without trusting a client-supplied type. */
    private static function _changeOnce($id, $restore)
    {
        $row = RowSnapshot::rows(
            'SELECT `doType` FROM `deletedObjects` WHERE `doID` = :id',
            [':id' => (int)$id]
        )[0] ?? [];
        // Exact comparisons only: the column collation matches 'BUNDLE' to
        // 'bundle', and the dispatch must not.
        $type = (string)($row['doType'] ?? '');
        switch ($type) {
            case self::TYPE_PRINTER:
                return self::changePrinter($id, $restore);
            case self::TYPE_HOST:
                return self::changeHost($id, $restore);
        }
        if (RecyclePolicy::isGeneric($type)) {
            return self::changeGeneric($id, $restore, $type);
        }
        if ('' !== $type && !in_array($type, self::_knownTypes(), true)) {
            return self::changeUnavailable($id, $restore, $type);
        }
        throw new \RuntimeException(_('That item is no longer in Recently Deleted.'), 404);
    }

    /**
     * Restores or purges an entry of a generic type (#3158).
     *
     * The FOR UPDATE read of the entry is the first statement of the
     * transaction, so a second restore, a purge or the retention sweep
     * waits for it and then finds no entry.
     *
     * @param int    $id      the deletedObjects id
     * @param bool   $restore whether to restore the object
     * @param string $type    the type, already matched exactly
     *
     * @return array what the restore skipped, cleared or pointed back
     */
    public static function changeGeneric($id, $restore, $type)
    {
        $entry = RecyclePolicy::activeTypes()[$type];
        $permission = $restore
            ? RecyclePolicy::restorePermission($type, $entry['node'])
            : $entry['node'] . '.delete';
        if (Authorization::refuses($permission)) {
            throw new \RuntimeException(_('Permission denied.'), 403);
        }
        return self::$DB->transaction(static function () use ($id, $restore, $type, $entry, $permission) {
            $row = RowSnapshot::rows(
                'SELECT `doType`,`doObjectID`,`doName`,`doSnapshot`'
                . ' FROM `deletedObjects` WHERE `doID` = :id FOR UPDATE',
                [':id' => (int)$id]
            )[0] ?? null;
            if (!$row || $type !== $row['doType']) {
                throw new \RuntimeException(_('That item is no longer in Recently Deleted.'), 404);
            }
            // A purge goes on without the copy: membershipSites() answers for
            // one that cannot be read.
            $snapshot = RecyclePolicy::readCopy($row['doSnapshot']);
            if ($restore && null === $snapshot) {
                throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
            }
            $objectID = (int)$row['doObjectID'];
            $sites = RecyclePolicy::membershipSites($entry['node'], $snapshot);
            if (!RecyclePolicy::archivedInScope($entry, $objectID, $sites)) {
                throw new \RuntimeException(_('The saved item is outside your scope.'), 403);
            }
            // A plugin copy with a role or user group mapping needs '*'
            // (#3158, unit 6). The check reads the copy, so it runs after
            // the read and before any write.
            if ($restore) {
                $permission = RecyclePolicy::restorePermission($type, $entry['node'], $snapshot);
                if (Authorization::refuses($permission)) {
                    throw new \RuntimeException(
                        _('This copy brings back access mappings. Restoring it needs the full administrator permission.'),
                        403
                    );
                }
            }
            $report = PrinterSnapshot::emptyReport();
            if ($restore) {
                if ('image' === $type) {
                    // The dedicated restore validates script ownership, scope
                    // and availability before inserting any assignment.
                    unset($snapshot['tables']['imagePostDownloadScripts'], $snapshot['edges']['imagePostDownloadScripts']);
                }
                $report = RowSnapshot::restoreGeneric($entry, $objectID, (string)$row['doName'], $snapshot);
                StoragePools::assertRestoredPlace($type, $objectID, $snapshot);
                if ('image' === $type) {
                    if (!empty($snapshot['imagePostDownloadScripts'])) {
                        \FOG\Util\ImagePostDownloadScripts::restore($objectID, $snapshot['imagePostDownloadScripts']);
                    }
                    // No move can run for an image that was deleted (#3128).
                    self::$DB->query('UPDATE `imageOnNode` SET `ionMoving` = 0 WHERE `ionImageID` = :id', [], [':id' => $objectID]);
                    // Create and edit refuse a folder that another image
                    // uses. A restore does not, so it says so (#4461).
                    $path = (string)($snapshot['root']['row']['imagePath'] ?? '');
                    if (null !== Image::pathOverlap($path, $objectID)) {
                        $report['sharedFolder'] = $path;
                    }
                } elseif ('storagenode' === $type) {
                    // Nor on a storage node that was deleted.
                    self::$DB->query('UPDATE `imageOnNode` SET `ionMoving` = 0 WHERE `ionNodeID` = :id', [], [':id' => $objectID]);
                }
                // The type, for the notes that only one type has (D6, D8).
                $report['type'] = $type;
                // A user that a directory signs in has no local password to
                // set (uAuthSource), so its note differs.
                $report['external'] = '' !== (string)($snapshot['root']['row']['uAuthSource'] ?? '');
                $report['remade'] = RecyclePolicy::remakeGenerated($type, $objectID);
                RowSnapshot::restoreExtra($type, $objectID, $snapshot);
                EntityEvents::restored($type, $objectID);
            }
            // The file deletes the entry holds (#3158): a restore cancels
            // them, a purge releases them. Before the entry goes, since its
            // foreign key releases them too.
            if (isset(RecyclePolicy::HELD_FILES[$type])) {
                $ended = self::_endHold((int)$id, $restore);
                if ($restore) {
                    $report['filesKept'] = $ended;
                    $report['canceledWork'] = $type;
                }
            }
            self::$DB->query('DELETE FROM `deletedObjects` WHERE `doID` = :id', [], [':id' => (int)$id]);
            if (!$restore && 'storagegroup' === $type) {
                // It waits for the COMMIT.
                FosScriptStore::forgetGroups([$objectID]);
            }
            self::_auditGeneric(
                $type,
                $restore ? 'restored' : 'purged',
                $objectID,
                (string)$row['doName'],
                $permission
            );
            return $report;
        });
    }

    /**
     * Handles an entry whose type FOG no longer has: its plugin was
     * removed. Only a holder of '*' sees or purges one. A restore is
     * refused with the plugin's name.
     *
     * @param int    $id      the deletedObjects id
     * @param bool   $restore whether to restore the object
     * @param string $type    the stored type
     *
     * @return array an empty report
     */
    public static function changeUnavailable($id, $restore, $type)
    {
        if (Authorization::refuses('*')) {
            throw new \RuntimeException(_('Permission denied.'), 403);
        }
        return self::$DB->transaction(static function () use ($id, $restore, $type) {
            $row = RowSnapshot::rows(
                'SELECT `doType`,`doObjectID`,`doName`,`doSnapshot`'
                . ' FROM `deletedObjects` WHERE `doID` = :id FOR UPDATE',
                [':id' => (int)$id]
            )[0] ?? null;
            if (!$row || $type !== $row['doType']) {
                throw new \RuntimeException(_('That item is no longer in Recently Deleted.'), 404);
            }
            if ($restore) {
                $plugin = (string)(json_decode((string)$row['doSnapshot'], true)['plugin'] ?? '');
                throw new \RuntimeException(
                    '' !== $plugin
                        ? sprintf(_('Not restored: the %s plugin that owns this item is not installed.'), $plugin)
                        : sprintf(_('Not restored: FOG has no %s type to restore it as.'), $type),
                    409
                );
            }
            self::$DB->query('DELETE FROM `deletedObjects` WHERE `doID` = :id', [], [':id' => (int)$id]);
            self::_auditGeneric($type, 'purged', (int)$row['doObjectID'], (string)$row['doName']);
            return PrinterSnapshot::emptyReport();
        });
    }

    /**
     * Every type FOG can still name: the registry and the legacy types.
     *
     * @return string[]
     */
    private static function _knownTypes()
    {
        return array_merge(array_keys(RecyclePolicy::registry()), RecyclePolicy::LEGACY);
    }

    /**
     * Records a generic deletion, restore or purge: the audit row on the
     * transaction connection, and History.
     *
     * @param string      $type       the type
     * @param string      $event      deleted, restored or purged
     * @param int         $id         the original id
     * @param string      $name       the original name
     * @param string|null $permission the permission checked. A restore
     *                                passes it. Null means <node>.delete
     *
     * @return void
     */
    private static function _auditGeneric($type, $event, $id, $name, $permission = null)
    {
        if (null === $permission) {
            $entry = RecyclePolicy::registry()[$type] ?? null;
            $permission = null === $entry ? '*' : $entry['node'] . '.delete';
        }
        // A stored type of a removed plugin is data: keep the audit type plain.
        $subject = strtolower((string)preg_replace('/[^A-Za-z0-9_]/', '', (string)$type));
        if (!Audit::recordAside([
            'type' => $subject . '.' . $event,
            'subjectType' => $subject,
            'subjectID' => $id,
            'subjectLabel' => $name,
            'permission' => $permission,
            'affectedCount' => 1,
            'renderable' => 1
        ])) {
            throw new \RuntimeException(_('Unable to record the recycle bin operation.'), 500);
        }
        $text = [
            'deleted' => '%1$s ID: %2$d Name: %3$s was moved to Recently Deleted.',
            'restored' => '%1$s ID: %2$d Name: %3$s was restored from Recently Deleted.',
            'purged' => '%1$s ID: %2$d Name: %3$s was removed from Recently Deleted for good.'
        ];
        self::logHistory(
            sprintf($text[$event], $subject, $id, $name),
            [
                'type' => 'deleted' === $event ? History::TYPE_DELETE : History::TYPE_LOG,
                'subjectType' => $subject,
                'subjectID' => $id,
                'subjectLabel' => $name
            ]
        );
    }

    /** Stores a menu event on the same connection as the archive operation. */
    private static function _auditMenu($event, $id, $name, $action, $text)
    {
        if (!Audit::recordAside([
            'type' => $event,
            'subjectType' => self::TYPE_MENU,
            'subjectID' => $id,
            'subjectLabel' => $name,
            'permission' => 'ipxe.' . $action,
            'text' => $text,
            'affectedCount' => 1,
            'renderable' => 1
        ])) {
            throw new \RuntimeException(_('Unable to record the menu recycle bin operation.'), 500);
        }
    }

    /** Commits a host restore or purge with its audit event. */
    public static function changeHost($id, $restore)
    {
        $action = $restore ? 'create' : 'delete';
        if (Authorization::refuses('host.' . $action)) {
            throw new \RuntimeException(_('Permission denied.'), 403);
        }
        return self::$DB->transaction(static function () use ($id, $restore, $action) {
            $bind = [':id' => (int)$id, ':type' => self::TYPE_HOST];
            $row = RowSnapshot::rows(
                'SELECT `doObjectID`,`doName`,`doSnapshot`'
                . ' FROM `deletedObjects` WHERE `doID` = :id AND `doType` = :type FOR UPDATE',
                $bind
            )[0] ?? null;
            if (!$row) {
                throw new \RuntimeException(_('That host is no longer in Recently Deleted.'), 404);
            }
            $hostID = (int)$row['doObjectID'];
            // As in changeGeneric(), also for a copy that cannot be read (#4511).
            $snapshot = RecyclePolicy::readCopy($row['doSnapshot']);
            if ($restore && null === $snapshot) {
                throw new \RuntimeException(_('The saved copy cannot be read.'), 409);
            }
            $sites = RecyclePolicy::membershipSites(self::TYPE_HOST, $snapshot);
            if (!Authorization::archivedObjectInScope(self::TYPE_HOST, $hostID, $sites)) {
                throw new \RuntimeException(_('The saved host is outside your sites.'), 403);
            }
            $report = PrinterSnapshot::emptyReport();
            if ($restore) {
                $report = HostSnapshot::restore($hostID, (string)$row['doName'], $snapshot);
                RowSnapshot::restoreExtensions(self::TYPE_HOST, $hostID, $snapshot, $report);
                // D11: a restored host is created again for a webhook.
                EntityEvents::restored(self::TYPE_HOST, $hostID);
            }
            self::$DB->query(
                'DELETE FROM `deletedObjects` WHERE `doID` = :id AND `doType` = :type',
                [],
                $bind
            );
            self::_auditHost($restore ? 'restored' : 'purged', $hostID, $row['doName'], $action);
            return $report;
        });
    }

    /** Records a host recycle-bin action without adding any snapshot values. */
    private static function _auditHost($event, $id, $name, $action)
    {
        if (!Audit::recordAside([
            'type' => 'host.' . $event,
            'subjectType' => 'host',
            'subjectID' => $id,
            'subjectLabel' => $name,
            'permission' => 'host.' . $action,
            'affectedCount' => 1,
            'renderable' => 1
        ])) {
            throw new \RuntimeException(_('Unable to record the host recycle bin operation.'), 500);
        }
    }

    /** Translates the current menu format to the original policy inputs. */
    private static function _menuSnapshot($json)
    {
        $snapshot = json_decode((string)$json, true);
        if (!isset($snapshot['version'])) {
            return $snapshot;
        }
        if (1 !== $snapshot['version'] || 'pxeMenu' !== ($snapshot['root']['table'] ?? null)) {
            return null;
        }
        $table = $snapshot['tables'];
        $pass = $table['pxeMenuPasswords'][0] ?? null;
        return [
            'row' => $snapshot['root']['row'],
            'scopes' => array_column($table['pxeMenuScopes'], 'pmsScopeID'),
            'password' => $pass ? [
                'id' => $pass['pmpID'] ?? null,
                'hash' => $pass['pmpHash'], 'setBy' => $pass['pmpSetBy'], 'setAt' => $pass['pmpSetAt']
            ] : null
        ];
    }

    /**
     * Refuses a printer delete that capturePrinter() would refuse, before
     * the route fires DELETEMASS_API. capturePrinter() checks again under
     * its row locks, so a printer that changes in between is still refused.
     *
     * @param array $ids the printer IDs the delete will fire the hook for
     *
     * @throws \RuntimeException code 403 when a printer or a link is out of scope
     *
     * @return void
     */
    public static function assertPrintersDeletable(array $ids)
    {
        foreach ($ids as $id) {
            self::_requirePrinterScope((int)$id);
            PrinterSnapshot::assertDeleteInScope((int)$id);
        }
    }

    /**
     * Captures a locked printer before the route touches its dependencies.
     *
     * @param array $row the live printer, locked by the delete transaction
     *
     * @return void
     */
    public static function capturePrinter(array $row)
    {
        $id = (int)$row['pID'];
        self::_requirePrinterScope($id);
        $name = $row['pAlias'];
        $snapshot = PrinterSnapshot::capture($row);
        self::_store(
            self::TYPE_PRINTER,
            $id,
            $name,
            RowSnapshot::captureExtensions(self::TYPE_PRINTER, $id, $snapshot)
        );
        self::_auditPrinter('deleted', $id, $name, 'delete');
        self::logHistory(
            sprintf('Printer ID: %d Name: %s has been successfully destroyed.', $id, $name),
            [
                'type' => History::TYPE_DELETE,
                'subjectType' => 'printer',
                'subjectID' => $id,
                'subjectLabel' => $name
            ]
        );
    }

    /**
     * Writes the "has failed to destroy" History row for each printer a
     * failed delete was about. It never throws: the caller is already
     * reporting the real failure.
     *
     * @param array  $ids   the printer IDs
     * @param string $error the failure message
     *
     * @return void
     */
    public static function logPrinterDeleteFailed(array $ids, $error)
    {
        foreach ($ids as $id) {
            try {
                // The sentence is FOGController's own, so it cannot drift
                // from the one every other failed destroy writes.
                $printer = new Printer((int)$id);
                self::logHistory(
                    $printer->failedDestroyText($error),
                    [
                        'type' => History::TYPE_DELETE_FAILED,
                        'subjectType' => 'printer',
                        'subjectID' => (int)$id,
                        'subjectLabel' => (string)$printer->get('name')
                    ]
                );
            } catch (\Throwable $e) {
                // The delete's own error is the one worth reporting.
            }
        }
    }

    /**
     * Writes an encoded snapshot with the common deletion metadata.
     *
     * @param string     $type  the object type
     * @param int        $id    the original object ID
     * @param string     $name  the object name
     * @param string     $json  the encoded snapshot
     * @param array|null $place where its files are, as filePlace() gives it;
     *                          null for a type that holds none
     *
     * @return object
     */
    private static function _store($type, $id, $name, $json, ?array $place = null)
    {
        $bind = [
            ':type' => $type,
            ':oid' => $id,
            ':name' => $name,
            ':snap' => $json,
            ':by' => self::_actorID(),
            // The storage zone, as every stored time is written, so the
            // retention sweep compares like with like.
            ':at' => self::storageNow()
        ];
        if (null !== $place) {
            $bind += [':path' => $place['path'], ':groups' => json_encode($place['groups'])];
        }
        return self::$DB->query(
            'INSERT INTO `deletedObjects`'
            . ' (`doType`,`doObjectID`,`doName`,`doSnapshot`,'
            . '`doDeletedBy`,`doDeletedAt`' . (null === $place ? '' : ',`doFilePath`,`doFileGroups`') . ')'
            . ' VALUES (:type, :oid, :name, :snap, :by, :at' . (null === $place ? '' : ', :path, :groups') . ')',
            [],
            $bind
        );
    }

    /**
     * Lists only display metadata for the requested authorized type, with
     * the permission each entry's restore needs (`restorePermission`).
     *
     * @param string $type the object type
     *
     * @return array
     */
    public static function listObjects($type)
    {
        $entry = self::types()[$type] ?? null;
        if (!$entry || !Authorization::can($entry['node'] . '.view')) {
            return [];
        }
        // A site-scoped node is judged by the membership saved in the
        // snapshot, and every node by the archived object, never by a live
        // row that reuses its id (#3158).
        $sited = null !== SiteScope::membership($entry['node']);
        // A plugin copy can need '*' to restore (restorePermission()).
        $plugin = RecyclePolicy::isPluginType($type);
        $rows = self::_rows(
            'SELECT d.`doID`,d.`doType`,d.`doName`,d.`doObjectID`,d.`doDeletedAt`,u.`uName`'
            . ($sited || $plugin ? ',d.`doSnapshot`' : '')
            . ' FROM `deletedObjects` d LEFT JOIN `users` u ON u.`uId` = d.`doDeletedBy`'
            . ' WHERE d.`doType` = :type ORDER BY d.`doDeletedAt` DESC,d.`doID` DESC',
            [':type' => $type]
        );
        if (null === $rows) {
            throw new \RuntimeException(_('Unable to read Recently Deleted.'), 500);
        }
        $result = [];
        foreach ($rows as $row) {
            // The collation matches 'BUNDLE' to 'bundle'. Only the exact
            // type is this type's entry.
            if ($type !== $row['doType']) {
                continue;
            }
            $snapshot = $sited || $plugin ? RecyclePolicy::readCopy($row['doSnapshot']) : [];
            $sites = RecyclePolicy::membershipSites($entry['node'], $snapshot);
            if (!RecyclePolicy::archivedInScope($entry, (int)$row['doObjectID'], $sites)) {
                continue;
            }
            $result[] = self::_listRow($row, $entry['label']) + [
                'objectType' => $type,
                'restorePermission' => RecyclePolicy::restorePermission($type, $entry['node'], $snapshot)
            ];
        }
        return $result;
    }

    /**
     * The entries whose type FOG no longer has, for a holder of '*' only.
     * Their plugin was removed, or the stored type does not match exactly.
     *
     * @return array as listObjects()
     */
    public static function listUnavailable()
    {
        if (!Authorization::can('*')) {
            return [];
        }
        $rows = self::_rows(
            'SELECT d.`doID`,d.`doType`,d.`doName`,d.`doObjectID`,d.`doDeletedAt`,d.`doSnapshot`,u.`uName`'
            . ' FROM `deletedObjects` d LEFT JOIN `users` u ON u.`uId` = d.`doDeletedBy`'
            . ' ORDER BY d.`doDeletedAt` DESC,d.`doID` DESC'
        );
        if (null === $rows) {
            throw new \RuntimeException(_('Unable to read Recently Deleted.'), 500);
        }
        $known = self::_knownTypes();
        $result = [];
        foreach ($rows as $row) {
            if (in_array($row['doType'], $known, true)) {
                continue;
            }
            $saved = (array)json_decode((string)$row['doSnapshot'], true);
            $plugin = (string)($saved['plugin'] ?? '');
            $label = sprintf(_('%s (unavailable type)'), $row['doType']);
            if ('' !== $plugin) {
                // A retired plugin cannot be installed again.
                $label = sprintf(
                    in_array(strtolower($plugin), Plugin::RETIRED, true)
                        ? _('%1$s (the %2$s plugin is retired)')
                        : _('%1$s (the %2$s plugin is not installed)'),
                    $row['doType'],
                    $plugin
                );
            }
            $result[] = self::_listRow($row, $label) + ['objectType' => (string)$row['doType']];
        }
        return $result;
    }

    /**
     * One grid row: display metadata only, never the snapshot.
     *
     * @param array  $row   the deletedObjects row
     * @param string $label the type's display name
     *
     * @return array
     */
    private static function _listRow(array $row, $label)
    {
        $days = (int)self::getSetting('FOG_RECYCLEBIN_RETENTION_DAYS');
        $now = self::niceDate();
        $deleted = self::niceDate($row['doDeletedAt']);
        $expires = $days > 0 ? (clone $deleted)->modify('+' . $days . ' days') : null;
        $remaining = _('Until permanently deleted');
        if ($expires) {
            $daysLeft = max(0, (int)floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400));
            if ($expires < $now) {
                $remaining = _('Awaiting retention cleanup');
            } elseif ($daysLeft < 1) {
                $remaining = _('Less than one day');
            } else {
                $remaining = sprintf(ngettext('%d day', '%d days', $daysLeft), $daysLeft);
            }
        }
        return [
            'id' => (int)$row['doID'],
            'type' => $label,
            'name' => (string)$row['doName'],
            'deletedBy' => (string)($row['uName'] ?? ''),
            'deletedAt' => self::toDisplay($row['doDeletedAt'])->format('Y-m-d H:i:s'),
            'retention' => $remaining
        ];
    }

    /**
     * Restores a printer or removes its snapshot permanently.
     *
     * @param int  $id      the snapshot ID
     * @param bool $restore whether to restore the object
     *
     * @return array what a restore skipped or restored with the default off
     */
    public static function changePrinter($id, $restore)
    {
        $action = $restore ? 'create' : 'delete';
        if (Authorization::refuses('printer.' . $action)) {
            throw new \RuntimeException(_('Permission denied.'), 403);
        }
        return self::$DB->transaction(static function () use ($id, $restore, $action) {
            $bind = [':id' => (int)$id, ':type' => self::TYPE_PRINTER];
            $row = self::_rows(
                'SELECT `doObjectID`,`doName`' . ($restore ? ',`doSnapshot`' : '')
                . ' FROM `deletedObjects` WHERE `doID` = :id AND `doType` = :type FOR UPDATE',
                $bind
            )[0] ?? null;
            if (!$row) {
                throw new \RuntimeException(_('That printer is no longer in Recently Deleted.'), 404);
            }
            $printerID = (int)$row['doObjectID'];
            // The archived printer, not a live row that reuses its id.
            if (!Authorization::archivedObjectInScope(self::TYPE_PRINTER, $printerID, [])) {
                throw new \RuntimeException(_('The printer is outside your object scope.'), 403);
            }
            $report = PrinterSnapshot::emptyReport();
            if ($restore) {
                $report = PrinterSnapshot::restore($printerID, $row['doName'], $row['doSnapshot']);
                $snapshot = (array)json_decode($row['doSnapshot'], true);
                RowSnapshot::restoreExtensions(self::TYPE_PRINTER, $printerID, $snapshot, $report);
            }
            self::$DB->query(
                'DELETE FROM `deletedObjects` WHERE `doID` = :id AND `doType` = :type',
                [],
                $bind
            );
            self::_auditPrinter(
                $restore ? 'restored' : 'purged',
                $printerID,
                $row['doName'],
                $action
            );
            return $report;
        });
    }

    /**
     * Checks the printer's object boundary.
     *
     * @param int $id the printer ID
     *
     * @return void
     */
    private static function _requirePrinterScope($id)
    {
        if (!Authorization::objectInScope('printer', $id)) {
            throw new \RuntimeException(_('The printer is outside your object scope.'), 403);
        }
    }

    /**
     * Records the operation in the same transaction as the change.
     *
     * @param string $event  the recycle-bin event
     * @param int    $id     the printer ID
     * @param string $name   the printer name
     * @param string $action the permission action
     *
     * @return void
     */
    private static function _auditPrinter($event, $id, $name, $action)
    {
        if (!Audit::recordAside([
            'type' => 'printer.' . $event,
            'subjectType' => 'printer',
            'subjectID' => $id,
            'subjectLabel' => $name,
            'permission' => 'printer.' . $action,
            'affectedCount' => 1,
            'renderable' => 1
        ])) {
            throw new \RuntimeException(_('Unable to record the printer recycle bin operation.'), 500);
        }
    }
    /**
     * Writes the audit row for each item that was moved to the bin.
     *
     * Call it only AFTER the delete succeeded. captureMenus() runs before
     * the delete, so an audit row written there would claim a deletion that
     * a failed delete never made.
     *
     * @param int[] $doIDs The deletedObjects ids captureMenus() returned.
     *
     * @return void
     */
    public static function recordDeleted(array $doIDs)
    {
        foreach ($doIDs as $doID) {
            $rows = self::_rows(
                'SELECT `doObjectID`,`doName` FROM `deletedObjects`'
                . ' WHERE `doID` = :id AND `doType` = :type',
                [':id' => (int)$doID, ':type' => self::TYPE_MENU]
            );
            if (!is_array($rows) || !isset($rows[0])) {
                continue;
            }
            PxeMenuPassword::audit(
                Audit::IPXEMENU_DELETED,
                (int)$rows[0]['doObjectID'],
                'moved to Recently Deleted',
                [
                    'permission' => 'ipxe.delete',
                    // The item is gone, so audit() cannot read its name.
                    'subjectLabel' => (string)$rows[0]['doName']
                ]
            );
        }
    }
    /**
     * Orders a batch for restore(): a snapshot whose parent menu is also in
     * the batch comes after that parent, so one batch can bring back a
     * submenu with its children whatever order they were posted in. Ties
     * keep the deletedObjects id ascending.
     *
     * @param int[] $doIDs The deletedObjects ids to restore.
     *
     * @return int[] The same ids, parents first.
     */
    public static function restoreOrder(array $doIDs)
    {
        $pending = [];
        foreach ($doIDs as $doID) {
            $pending[(int)$doID] = (int)$doID;
        }
        ksort($pending);
        $oid = [];
        $parent = [];
        foreach ($pending as $doID) {
            $rows = self::_rows(
                'SELECT `doObjectID`,`doSnapshot` FROM `deletedObjects`'
                . ' WHERE `doID` = :id AND `doType` = :type',
                [':id' => $doID, ':type' => self::TYPE_MENU]
            );
            if (!is_array($rows) || !isset($rows[0])) {
                continue;
            }
            $snap = self::_menuSnapshot($rows[0]['doSnapshot']);
            $oid[$doID] = (int)$rows[0]['doObjectID'];
            $parent[$doID] = is_array($snap) && isset($snap['row']['pxeParentID'])
                ? (int)$snap['row']['pxeParentID']
                : 0;
        }
        $ordered = [];
        while (count($pending) > 0) {
            $before = count($pending);
            $waiting = [];
            foreach ($pending as $doID) {
                $waiting[$oid[$doID] ?? 0] = true;
            }
            foreach ($pending as $doID) {
                $p = $parent[$doID] ?? 0;
                // Wait while the parent is still pending (not itself).
                if ($p > 0 && $p !== ($oid[$doID] ?? 0) && isset($waiting[$p])) {
                    continue;
                }
                $ordered[] = $doID;
                unset($pending[$doID]);
            }
            // A loop of parents cannot be ordered: take the rest as they are.
            if (count($pending) === $before) {
                foreach ($pending as $doID) {
                    $ordered[] = $doID;
                }
                break;
            }
        }
        return $ordered;
    }
    /**
     * Puts one deleted menu item back, with its original id.
     *
     * Nothing is written when a check refuses. The checks: no other item has
     * the name, no other row has the id, the parent menu still exists, and
     * every network the item was limited to still exists. Restoring with
     * fewer networks would show the item on more networks than before.
     *
     * @param int $doID The deletedObjects.doID.
     *
     * @return array ok (bool), message (string) and id (int, the restored
     *               pxeMenu.pxeID, 0 when nothing was restored).
     */
    public static function restore($doID)
    {
        try {
            return self::$DB->transaction(static function () use ($doID) {
                return self::_restoreMenu((int)$doID);
            });
        } catch (\Throwable $e) {
            // A refusal of RowSnapshot has a text for the user. Any other
            // error can hold a statement, so only the log gets it.
            if (409 === $e->getCode() && !$e instanceof \PDOException) {
                return ['ok' => false, 'message' => $e->getMessage(), 'id' => 0];
            }
            self::logFault(sprintf('Deleted menu item %d could not be restored: %s', (int)$doID, $e->getMessage()));
            return ['ok' => false, 'message' => _('The database refused the write. Nothing was restored.'), 'id' => 0];
        }
    }

    /** Restores one menu under the archive row lock. */
    private static function _restoreMenu($doID)
    {
        $refuse = function ($message) {
            return ['ok' => false, 'message' => $message, 'id' => 0];
        };
        $dbFault = _('The database refused a read. Nothing was restored.');
        $rows = self::_rows(
            'SELECT `doObjectID`,`doName`,`doSnapshot` FROM `deletedObjects`'
            . ' WHERE `doID` = :id AND `doType` = :type FOR UPDATE',
            [':id' => $doID, ':type' => self::TYPE_MENU]
        );
        if (null === $rows) {
            return $refuse($dbFault);
        }
        if (!isset($rows[0])) {
            return $refuse(_('That item is not in Deleted Menu Items.'));
        }
        $name = (string)$rows[0]['doName'];
        $snap = self::_menuSnapshot($rows[0]['doSnapshot']);
        $row = is_array($snap) && isset($snap['row']) && is_array($snap['row'])
            ? $snap['row']
            : [];
        if (!isset($row['pxeID'], $row['pxeName'])
            || (int)$row['pxeID'] !== (int)$rows[0]['doObjectID'] || $row['pxeName'] !== $name
        ) {
            return $refuse(
                sprintf(_('The saved copy of %s cannot be read.'), $name)
            );
        }
        $menuID = (int)$row['pxeID'];
        $scopes = [];
        foreach ((array)($snap['scopes'] ?? []) as $scope) {
            $scopes[] = (int)$scope;
        }
        $password = isset($snap['password']) && is_array($snap['password'])
            ? $snap['password']
            : null;

        $clash = self::_rows(
            'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = :name LIMIT 1 FOR UPDATE',
            [':name' => (string)$row['pxeName']]
        );
        if (null === $clash) {
            return $refuse($dbFault);
        }
        if (isset($clash[0])) {
            return $refuse(
                sprintf(
                    _('Not restored: item %1$d already has the name %2$s.'),
                    (int)$clash[0]['pxeID'],
                    $name
                )
            );
        }
        $taken = self::_rows(
            'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeID` = :id FOR UPDATE',
            [':id' => $menuID]
        );
        if (null === $taken) {
            return $refuse($dbFault);
        }
        if (isset($taken[0])) {
            return $refuse(
                sprintf(
                    _('Not restored: another item now has the id %1$d (%2$s).'),
                    $menuID,
                    $name
                )
            );
        }
        if (null !== ($row['pxeParentID'] ?? null)) {
            $parent = self::_rows(
                'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeID` = :id FOR UPDATE',
                [':id' => (int)$row['pxeParentID']]
            );
            if (null === $parent) {
                return $refuse($dbFault);
            }
            if (!isset($parent[0])) {
                $parentName = self::_snapshotName((int)$row['pxeParentID']);
                return $refuse(
                    sprintf(
                        _('Not restored: restore its parent menu %1$s first (%2$s).'),
                        '' !== $parentName
                            ? $parentName
                            : '#' . (int)$row['pxeParentID'],
                        $name
                    )
                );
            }
        }
        // A WinPE entry (#2914) names its media with a foreign key. Media
        // deleted since would fail the INSERT, so it is refused here, as a
        // parent menu is.
        if (null !== ($row['pxeWinpeID'] ?? null)) {
            $media = self::_rows(
                'SELECT `wpmID` FROM `winpeMedia` WHERE `wpmID` = :id FOR UPDATE',
                [':id' => (int)$row['pxeWinpeID']]
            );
            if (null === $media) {
                return $refuse($dbFault);
            }
            if (!isset($media[0])) {
                return $refuse(
                    sprintf(
                        _('Not restored: the WinPE media of %s no longer exists.'),
                        $name
                    )
                );
            }
        }
        if (count($scopes) > 0) {
            $marks = [];
            $bind = [];
            foreach ($scopes as $n => $scope) {
                $marks[] = ':s' . $n;
                $bind[':s' . $n] = $scope;
            }
            $have = self::_rows(
                'SELECT `nsID`,`nsNetwork` FROM `networkScopes` WHERE `nsID` IN ('
                . implode(',', $marks) . ') FOR UPDATE',
                $bind
            );
            if (null === $have) {
                return $refuse($dbFault);
            }
            $present = [];
            $noNetwork = [];
            foreach ($have as $found) {
                $present[(int)$found['nsID']] = true;
                if (!NetworkScopes::hasNetwork(['network' => $found['nsNetwork']])) {
                    $noNetwork[] = (int)$found['nsID'];
                }
            }
            // The network was cleared after the delete, so the scope can not
            // be a menu limit any more (#3688).
            if (count($noNetwork) > 0) {
                return $refuse(
                    sprintf(
                        _('Not restored: scope(s) %1$s have no network (%2$s).'),
                        implode(', ', $noNetwork),
                        $name
                    )
                );
            }
            $gone = [];
            foreach ($scopes as $scope) {
                if (!isset($present[$scope])) {
                    $gone[] = $scope;
                }
            }
            if (count($gone) > 0) {
                return $refuse(
                    sprintf(
                        _('Not restored: network(s) %1$s no longer exist (%2$s).'),
                        implode(', ', $gone),
                        $name
                    )
                );
            }
        }
        $note = '';
        if (1 === (int)($row['pxeDefault'] ?? 0)) {
            $default = self::_rows(
                'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeDefault` = 1 LIMIT 1 FOR UPDATE'
            );
            if (null === $default) {
                return $refuse($dbFault);
            }
            if (isset($default[0])) {
                $row['pxeDefault'] = 0;
                $note = ' ' . _(
                    'It is not the default item, because another item is now the default.'
                );
            }
        }
        $setBy = null;
        if (null !== $password && null !== ($password['setBy'] ?? null)) {
            $user = self::_rows(
                'SELECT `uId` FROM `users` WHERE `uId` = :id FOR UPDATE',
                [':id' => (int)$password['setBy']]
            );
            if (null === $user) {
                return $refuse($dbFault);
            }
            $setBy = isset($user[0]) ? (int)$password['setBy'] : null;
        }

        RowSnapshot::insert('pxeMenu', $row);
        foreach ($scopes as $scope) {
            RowSnapshot::insert('pxeMenuScopes', ['pmsMenuID' => $menuID, 'pmsScopeID' => $scope]);
        }
        if (null !== $password) {
            RowSnapshot::insert('pxeMenuPasswords', [
                'pmpMenuID' => $menuID,
                'pmpHash' => (string)$password['hash'],
                'pmpSetBy' => $setBy,
                'pmpSetAt' => $password['setAt'] ?? null
            ] + (isset($password['id']) ? ['pmpID' => $password['id']] : []));
        }
        $report = ['skipped' => []];
        RowSnapshot::restoreExtensions(self::TYPE_MENU, $menuID, (array)json_decode($rows[0]['doSnapshot'], true), $report);
        if ($report['skipped']) {
            $note .= ' ' . sprintf(
                _('Saved plugin rows that were not restored: %d.'),
                count($report['skipped']) + ($report['skippedChildren'] ?? 0)
            );
        }
        self::$DB->query('DELETE FROM `deletedObjects` WHERE `doID` = :id', [], [':id' => $doID]);
        self::_auditMenu(Audit::IPXEMENU_RESTORED, $menuID, $name, 'create', 'restored from Recently Deleted');
        return [
            'ok' => true,
            // fog.recyclebin.list.js cuts this sentence off to show the note.
            // Its text is 'menu-restored' in RecycleBinManagement::index():
            // keep the two the same.
            'message' => sprintf(_('Restored %s.'), $name) . $note,
            'id' => $menuID
        ];
    }
    /**
     * Removes one snapshot for good.
     *
     * @param int $doID The deletedObjects.doID.
     *
     * @return bool|null False when the snapshot is not there, null when the
     *                   delete failed and the snapshot stays (logged).
     */
    public static function purge($doID)
    {
        try {
            return self::$DB->transaction(static function () use ($doID) {
                $bind = [':id' => (int)$doID, ':type' => self::TYPE_MENU];
                $row = RowSnapshot::rows(
                    'SELECT `doObjectID`,`doName` FROM `deletedObjects`'
                    . ' WHERE `doID` = :id AND `doType` = :type FOR UPDATE',
                    $bind
                )[0] ?? null;
                if (!$row) {
                    return false;
                }
                self::$DB->query(
                    'DELETE FROM `deletedObjects` WHERE `doID` = :id AND `doType` = :type',
                    [],
                    $bind
                );
                self::_auditMenu(
                    Audit::IPXEMENU_PURGED,
                    (int)$row['doObjectID'],
                    (string)$row['doName'],
                    'delete',
                    'removed from Recently Deleted for good'
                );
                return true;
            });
        } catch (\Throwable $e) {
            self::logFault(
                sprintf('Deleted menu item %d could not be deleted for good: %s', (int)$doID, $e->getMessage())
            );
            return null;
        }
    }
    /**
     * Removes snapshots without an audit row. A delete that failed after
     * captureMenus() calls this, because the item is still there.
     *
     * @param int[] $doIDs The deletedObjects ids captureMenus() returned.
     *
     * @return void
     */
    public static function discard(array $doIDs)
    {
        foreach ($doIDs as $doID) {
            self::$DB->query(
                'DELETE FROM `deletedObjects` WHERE `doID` = :id',
                [],
                [':id' => (int)$doID]
            );
        }
    }
    /**
     * The menu items in the bin, newest first.
     *
     * Never the snapshot and never the hash: whether a password and networks
     * were set, and nothing more.
     *
     * @return array id, name, objectID, deletedBy (a user name, '' when the
     *               user is gone), deletedAt (the storage zone), hasPassword
     *               and hasNetworks.
     */
    public static function listMenus()
    {
        $rows = self::_rows(
            'SELECT d.`doID`,d.`doName`,d.`doObjectID`,d.`doDeletedAt`,'
            . 'd.`doSnapshot`,u.`uName`'
            . ' FROM `deletedObjects` d'
            . ' LEFT JOIN `users` u ON u.`uId` = d.`doDeletedBy`'
            . ' WHERE d.`doType` = :type'
            . ' ORDER BY d.`doDeletedAt` DESC, d.`doID` DESC',
            [':type' => self::TYPE_MENU]
        );
        $list = [];
        foreach ((array)$rows as $row) {
            $snap = self::_menuSnapshot($row['doSnapshot']);
            $list[] = [
                'id' => (int)$row['doID'],
                'name' => (string)$row['doName'],
                'objectID' => (int)$row['doObjectID'],
                'deletedBy' => (string)($row['uName'] ?? ''),
                'deletedAt' => (string)$row['doDeletedAt'],
                'hasPassword' => is_array($snap)
                    && !empty($snap['password']),
                'hasNetworks' => is_array($snap)
                    && !empty($snap['scopes'])
            ];
        }
        return $list;
    }
    /**
     * The name of a deleted menu item, by its original id, for a message
     * about its child.
     *
     * @param int $menuID The original pxeMenu.pxeID.
     *
     * @return string The name, '' when the bin has no copy.
     */
    private static function _snapshotName($menuID)
    {
        $rows = self::_rows(
            'SELECT `doName` FROM `deletedObjects`'
            . ' WHERE `doObjectID` = :id AND `doType` = :type'
            . ' ORDER BY `doID` DESC LIMIT 1',
            [':id' => (int)$menuID, ':type' => self::TYPE_MENU]
        );
        return isset($rows[0]['doName']) ? (string)$rows[0]['doName'] : '';
    }
    /**
     * The user who is deleting. Under impersonation, the real administrator,
     * as the audit row names.
     *
     * @return int|null The users.uId, null when nobody is signed in.
     */
    private static function _actorID()
    {
        $id = Identity::isImpersonating()
            ? Identity::realUserID()
            : (
                self::$FOGUser instanceof User && self::$FOGUser->isValid()
                    ? (int)self::$FOGUser->get('id')
                    : 0
            );
        return $id > 0 ? $id : null;
    }
    /**
     * Runs one read and returns its rows.
     *
     * @param string $sql           The statement.
     * @param array  $bind          The bound values.
     * @param bool   $emptyIfMissing Read a missing table as no rows.
     *
     * @return array|null The rows, null when the read failed.
     */
    private static function _rows($sql, array $bind = [], $emptyIfMissing = false)
    {
        $result = self::$DB->query($sql, [], $bind);
        if (false !== $result->error) {
            return $emptyIfMissing && self::TABLE_MISSING === (int)$result->errorCode
                ? []
                : null;
        }
        $result = $result->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
        if (false !== $result->error) {
            return null;
        }
        return (array)$result->get();
    }
}
