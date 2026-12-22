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

use FOG\Base\FOGController;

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

    public function save()
    {
        $type = strtolower(trim((string)$this->get('pathtype')));
        if (!in_array($type, ['image', 'snapin'], true)) {
            throw new \Exception(_('Invalid pathtype'));
        }
        $this->set('pathtype', ucfirst($type));
        $this->set('path', $this->normalizeQueuePath($this->get('path')));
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
     * @param string $pathtype       Image or Snapin
     * @param string $path           the path the object names
     * @param int    $storagegroupID the storage group to delete it from
     * @param int    $doID           the deletedObjects id that holds it
     *
     * @throws \PDOException when the row cannot be written: nothing is deleted
     *
     * @return bool false for a path the queue refuses: the file is kept
     */
    public static function queueHeld($pathtype, $path, $storagegroupID, $doID)
    {
        try {
            $path = (new self())->normalizeQueuePath($path);
        } catch (\Exception $e) {
            return false;
        }
        $result = self::$DB->query(
            'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
            . ' `fdqCreateBy`, `fdqState`, `fdqPathType`, `fdqHoldDoID`)'
            . ' VALUES (:path, :group, :created, :by, :state, :type, :hold)',
            [],
            [
                ':path' => $path,
                ':group' => (int)$storagegroupID,
                ':created' => self::storageNow(),
                ':by' => (string)self::$FOGUser->get('name'),
                ':state' => self::getQueuedState(),
                ':type' => ucfirst(strtolower((string)$pathtype)),
                ':hold' => (int)$doID
            ]
        );
        if (false !== $result->error) {
            throw new \PDOException('Unable to queue the held file delete');
        }
        return true;
    }
}
