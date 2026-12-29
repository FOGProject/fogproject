<?php
/**
 * File Delete Queue.
 *
 * PHP version 7.4+
 *
 * @category FileDeleteQueue
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\StoragePaths;

/**
 * File Delete Queue.
 *
 * @category FileDeleteQueue
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FileDeleteQueue extends FOGController
{
    /**
     * The table name.
     *
     * @var string
     */
    protected $databaseTable = 'fileDeleteQueue';
    /**
     * The table fields.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'fdqID',
        'path' => 'fdqPathName',
        'storagegroupID' => 'fdqStorageGroupID',
        'createdTime' => 'fdqCreateDate',
        'createdBy' => 'fdqCreateBy',
        'completedTime' => 'fdqCompletedDate',
        'stateID' => 'fdqState',
        'pathtype' => 'fdqPathType'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'path',
        'pathtype',
        'storagegroupID'
    ];
    /**
     * What a queued path can belong to, in lowercase.
     *
     * @var string[]
     */
    const PATH_TYPES = ['image', 'snapin'];
    /**
     * The characters that fdqPathName holds. A database server that is not
     * strict cuts a longer path without an error, and the row would then name
     * another folder (#3494).
     *
     * @var int
     */
    const PATH_LENGTH = 255;
    private function normalizeQueuePath($path)
    {
        $path = str_replace('\\', '/', trim((string)$path));
        if ($path === '' || strpos($path, "\0") !== false) {
            throw new \Exception(_('Invalid delete path'));
        }
        if (preg_match('#^(/|[A-Za-z]:/)#', $path) || preg_match('#(^|/)\\.\\.(/|$)#', $path)) {
            throw new \Exception(_('Path escapes storage root'));
        }
        return ltrim($path, '/');
    }

    /**
     * A queued row deletes the file, so writing one needs the delete
     * permission of what the file belongs to. On an edit, that is also the
     * permission of the stored row.
     *
     * save() calls it.
     *
     * @throws \Exception code 403
     *
     * @return void
     */
    public function assertAssignable()
    {
        $types = [$this->get('pathtype')];
        if ((int)$this->get('id') > 0) {
            $types[] = (new self((int)$this->get('id')))->get('pathtype');
        }
        foreach ($types as $type) {
            $type = strtolower(trim((string)$type));
            Authorization::assertActorPermission(
                in_array($type, self::PATH_TYPES, true) ? $type . '.delete' : '*',
                _('You cannot queue a file delete for a type of object you cannot delete.')
            );
        }
    }

    /**
     * Refuses a row from a REST client that the delete of the object itself
     * would refuse.
     *
     * Route calls this on a create, an edit and a bulk edit. save() cannot
     * make the check: core queues a file beside the delete of its object, so
     * the object may be gone, and a second image may name the same path.
     *
     * An edit checks the stored path too. A path that no object names exactly
     * (a folder inside an image, another letter case) needs full access.
     *
     * @throws \Exception code 403 without full access for a path of no
     *                    object; code 409 when an object is protected, or a
     *                    host outside the caller's sites uses the image
     *
     * @return void
     */
    public function assertObjectDeletable()
    {
        // First, so a caller with no delete permission learns nothing here.
        $this->assertAssignable();
        $rows = [$this];
        if ((int)$this->get('id') > 0) {
            $rows[] = new self((int)$this->get('id'));
        }
        foreach ($rows as $row) {
            $image = 'image' === strtolower(trim((string)$row->get('pathtype')));
            $path = $this->normalizeQueuePath($row->get('path'));
            $query = self::$DB->link()->prepare(
                $image
                ? 'SELECT `imageID`, `imagePath`, `imageProtect` FROM `images` WHERE `imagePath` = ?'
                : 'SELECT `sID`, `sFilePath`, `snapinProtect` FROM `snapins` WHERE `sFilePath` = ?'
            );
            $query->execute([$path]);
            // The database compares without letter case; the disk does not.
            $found = array_filter(
                $query->fetchAll(\PDO::FETCH_NUM),
                static function ($object) use ($path) {
                    return $path === (string)$object[1];
                }
            );
            if (count($found) < 1) {
                Authorization::assertPermission(
                    '*',
                    _('Only a user with full access can queue the delete of a path that no image or snapin uses.')
                );
                continue;
            }
            if (array_filter(array_column($found, 2))) {
                throw new \Exception(
                    $image
                    ? _('Image is protected and cannot be deleted')
                    : _('Snapin is protected and cannot be deleted'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if ($image) {
                Image::assertDeleteInScope(array_column($found, 0));
            }
        }
    }

    public function save()
    {
        $this->assertAssignable();
        $type = strtolower(trim((string)$this->get('pathtype')));
        if (!in_array($type, self::PATH_TYPES, true)) {
            throw new \Exception(_('Invalid pathtype'));
        }
        $this->set('pathtype', ucfirst($type));
        $this->set('path', $this->normalizeQueuePath($this->get('path')));
        $id = (int)$this->get('id');
        if ($id > 0) {
            $query = self::$DB->link()->prepare(
                'SELECT fdqPathName, fdqStorageGroupID, fdqPathType, fdqState FROM fileDeleteQueue'
                . ' WHERE fdqID = ? AND fdqTargetsBound = 1'
            );
            $query->execute([$id]);
            $stored = $query->fetch(\PDO::FETCH_NUM);
            if ($stored && [(string)$stored[0], (int)$stored[1], (string)$stored[2], (int)$stored[3]] !== [
                (string)$this->get('path'), (int)$this->get('storagegroupID'), $this->get('pathtype'), (int)$this->get('stateID'),
            ]) {
                throw new \RuntimeException(
                    _('Cancel a bound file delete from Task Management. Its path, storage group and state cannot be edited.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
        }
        return parent::save();
    }

    /**
     * Queues a file delete that a Recently Deleted entry holds (#3158).
     *
     * The image or snapin delete calls it in its own transaction, after the
     * entry is stored, so the row and the entry commit together or not at
     * all. FOGFileDeleter skips the row while the entry exists. The column
     * is not a model field, so the row is written here, with the path rule
     * save() uses.
     *
     * A path longer than PATH_LENGTH cannot be queued, so it refuses the
     * delete too (#3494).
     *
     * @param string $pathtype       Image or Snapin
     * @param string $path           the path the object names
     * @param int    $storagegroupID the storage group to delete it from
     * @param int    $doID           the deletedObjects id that holds it
     * @param int    $imageID        the image whose placement is being removed, or 0 for snapins
     *
     * @throws \Exception    when the path would leave the storage folder, or
     *                       is too long
     * @throws \PDOException when the row cannot be written. Nothing is deleted
     *                       in either case
     *
     * @return void
     */
    public static function queueHeld($pathtype, $path, $storagegroupID, $doID, int $imageID = 0)
    {
        $path = (new self())->normalizeQueuePath($path);
        if (mb_strlen($path, 'UTF-8') > self::PATH_LENGTH) {
            throw new \Exception(
                _('The path is too long, so its files cannot be queued for deletion. Delete the item without its files, then remove them on the storage node.')
            );
        }
        $result = self::$DB->query(
            'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
            . ' `fdqCreateBy`, `fdqState`, `fdqPathType`, `fdqHoldDoID`, `fdqTargetsBound`)'
            . ' VALUES (:path, :group, :created, :by, :state, :type, :hold, :bound)',
            [],
            [
                ':path' => $path,
                ':group' => (int)$storagegroupID,
                ':created' => self::storageNow(),
                ':by' => (string)self::$FOGUser->get('name'),
                ':state' => self::getQueuedState(),
                ':type' => ucfirst(strtolower((string)$pathtype)),
                ':hold' => (int)$doID,
                ':bound' => (int)($imageID > 0)
            ]
        );
        if (false !== $result->error) {
            throw new \PDOException('Unable to queue the held file delete');
        }
        if ($imageID > 0) {
            StoragePaths::bindDeleteTargets((int)self::$DB->insertId(), $imageID, (int)$storagegroupID);
        }
    }

    /** Queue just the pinned source of a verified Current move. */
    public static function queueCurrentMove(string $path, int $groupID, int $nodeID, array $source): int
    {
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The old copy must be queued in the move transaction.');
        }
        $path = (new self())->normalizeQueuePath($path);
        if (mb_strlen($path, 'UTF-8') > self::PATH_LENGTH) {
            throw new \RuntimeException(_('The current image path is too long to queue its old copy for removal.'));
        }
        $st = self::$DB->link()->prepare(
            'INSERT INTO fileDeleteQueue (fdqPathName, fdqStorageGroupID, fdqCreateDate, fdqCreateBy, fdqState, fdqPathType, fdqTargetsBound)'
            . " VALUES (?, ?, ?, 'FOG', ?, 'Image', 1)"
        );
        $st->execute([$path, $groupID, self::storageNow(), self::getQueuedState()]);
        $queueID = (int)self::$DB->insertId();
        $st = self::$DB->link()->prepare(
            'INSERT INTO fileDeleteTargets (fdtQueueID, fdtNodeID, fdtPoolID, fdtUUID, fdtRoot) VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$queueID, $nodeID, $source['id'], $source['uuid'], $source['ftppath']]);
        return $queueID;
    }
}
