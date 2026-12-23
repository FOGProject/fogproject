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
     * Public, so the bulk edit can check every row before its transaction
     * opens (Route::_joiningUpdate()). save() calls it too.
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

    /**
     * The rows that delete the files of these images or snapins: one for each
     * path and storage group, not saved, and for an image two more for the
     * copies a capture kept beside it (Image::ASIDE, Image::ASIDE_OLD). An
     * item with no group row uses the lowest group, as
     * Image::loadStoragegroups() does.
     *
     * Call it before the delete, which removes what it reads, and queueRows()
     * after it. A failed read and a path that cannot be queued both refuse
     * here, while the items are still there. So it does not use the models:
     * a model answers a failed read like a missing row.
     *
     * A path longer than PATH_LENGTH cannot be queued, so it refuses too. The
     * two kept copies can be too long when the path itself is not. Such a
     * copy is not queued: it stays on the node, and the log names it.
     *
     * @param string $class Image or Snapin
     * @param array  $ids   the item ids
     *
     * @throws \Exception
     *
     * @return FileDeleteQueue[]
     */
    public static function rowsFor($class, array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $class = ucfirst(strtolower($class));
        $query = self::$DB->link()->prepare(
            (
                'Image' === $class
                ? 'SELECT `imageName`, `imagePath`, `igaStorageGroupID` FROM `images`'
                . ' LEFT JOIN `imageGroupAssoc` ON `igaImageID` = `imageID` WHERE `imageID`'
                : 'SELECT `sName`, `sFilePath`, `sgaStorageGroupID` FROM `snapins`'
                . ' LEFT JOIN `snapinGroupAssoc` ON `sgaSnapinID` = `sID` WHERE `sID`'
            )
            . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $query->execute($ids);
        $items = $query->fetchAll(\PDO::FETCH_NUM);
        $lowest = (int)self::$DB->link()->query('SELECT MIN(`ngID`) FROM `nfsGroups`')->fetchColumn();
        $rows = [];
        foreach ($items as list($name, $path, $groupID)) {
            // An item can be stored with a slash in front.
            $path = ltrim(trim((string)$path), '/');
            $groupID = (int)$groupID ?: $lowest;
            if ('' === $path || !$groupID) {
                continue;
            }
            try {
                $path = (new self())->normalizeQueuePath($path);
                if (mb_strlen($path, 'UTF-8') > self::PATH_LENGTH) {
                    throw new \Exception(
                        _('The path is too long, so its files cannot be queued for deletion. Delete the item without its files, then remove them on the storage node.')
                    );
                }
            } catch (\Exception $e) {
                throw new \Exception(\Initiator::e($name) . ': ' . $e->getMessage());
            }
            $paths = [$path];
            if ('Image' === $class) {
                // The replaced copies a capture kept beside the image go too
                // (#3494). Most images have none: the file deleter then has
                // nothing to do.
                foreach ([Image::ASIDE, Image::ASIDE_OLD] as $aside) {
                    $kept = rtrim($path, '/') . $aside;
                    if (mb_strlen($kept, 'UTF-8') > self::PATH_LENGTH) {
                        error_log('FOG file delete queue: path too long, not queued: ' . $kept);
                        continue;
                    }
                    $paths[] = $kept;
                }
            }
            foreach ($paths as $path) {
                $rows[$groupID . '/' . $path] = (new self())
                    ->set('path', $path)
                    ->set('pathtype', $class)
                    ->set('createdTime', self::storageNow())
                    ->set('stateID', self::getQueuedState())
                    ->set('createdBy', self::$FOGUser->get('name'))
                    ->set('storagegroupID', $groupID);
            }
        }
        return array_values($rows);
    }

    /**
     * Saves the rows of rowsFor(), after the delete of their objects: the
     * file deleter keeps a file that an object still names, and a failed
     * delete must queue nothing.
     *
     * @param FileDeleteQueue[] $rows the rows
     *
     * @throws \Exception when a row is not saved
     *
     * @return void
     */
    public static function queueRows(array $rows)
    {
        $failed = 0;
        foreach ($rows as $row) {
            try {
                $failed += $row->save() ? 0 : 1;
            } catch (\Exception $e) {
                error_log('FOG file delete queue: ' . $e->getMessage());
                $failed++;
            }
        }
        if ($failed) {
            throw new \Exception(
                _('The item is deleted, but FOG could not queue all of its files for deletion. Remove them on the storage node.')
            );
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
        return parent::save();
    }
}
