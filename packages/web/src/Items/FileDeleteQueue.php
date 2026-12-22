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
