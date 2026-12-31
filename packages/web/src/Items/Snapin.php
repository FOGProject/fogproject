<?php
/**
 * The snapin object.
 *
 * PHP version 7.4+
 *
 * @category Snapin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Exception\DuplicateKey;
use FOG\Exception\SnapinFileProtected;
use FOG\Exception\SnapinSaveException;
use FOG\Exception\UploadException;
use FOG\Managers\FileDeleteQueueManager;
use FOG\Managers\SnapinManager;
use FOG\Net\FOGSSH;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\SyncPathRules;
use FOG\Util\UploadLimit;

/**
 * The snapin object.
 *
 * @category Snapin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Snapin extends FOGController
{
    /**
     * The OS values a snapin can be limited to. The empty value is any OS. The others are the `os` an agent sends at enroll (Go GOOS).
     * The one list of values for the form, the save and the API document.
     * The form's labels are literal _() calls in SnapinManagement.
     *
     * @var array
     */
    const OSES = ['', 'windows', 'linux', 'darwin'];
    /**
     * How many times one task may be sent again after a reboot it asked
     * for (reboot_rerun), when the snapin sets no limit of its own, and the
     * range a snapin's own limit (its Max reboot re-runs field) may take.
     * The next reboot_rerun answer past the limit fails the task, so an
     * installer that always asks for a reboot cannot loop forever.
     */
    const REBOOT_RERUNS_DEFAULT = 5;
    const REBOOT_RERUNS_MIN = 1;
    const REBOOT_RERUNS_MAX = 20;
    /**
     * Whether an allowRemotePull value of an API create or an import asks to
     * share the snapin. Any value but an off one does.
     *
     * @param mixed $value the value, or null when none was sent
     *
     * @return bool
     */
    public static function asksToShare($value)
    {
        return null !== $value
            && (!is_scalar($value) || false !== filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE));
    }
    /**
     * A posted "Run on" value, or '' (any OS) when it is not in OSES.
     *
     * @param mixed $os the posted value
     *
     * @return string
     */
    public static function cleanOS($os)
    {
        $os = trim((string)$os);
        return in_array($os, self::OSES, true) ? $os : '';
    }
    /**
     * The snapin table.
     *
     * @var string
     */
    protected $databaseTable = 'snapins';
    /**
     * The snapin table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'sID',
        'name' => 'sName',
        'description' => 'sDesc',
        'file' => 'sFilePath',
        'args' => 'sArgs',
        'createdTime' => 'sCreateDate',
        'createdBy' => 'sCreator',
        'reboot' => 'sReboot',
        'shutdown' => 'sShutdown',
        'runWith' => 'sRunWith',
        'runWithArgs' => 'sRunWithArgs',
        'protected' => 'snapinProtect',
        'isEnabled' => 'sEnabled',
        'toReplicate' => 'sReplicate',
        'hide' => 'sHideLog',
        'beforeSoftware' => 'sBeforeSoftware',
        // The OS the snapin runs on: windows, linux, darwin. Empty is any
        // OS (schema 466). The agent queue skips a snapin for another OS.
        'os' => 'sOS',
        'timeout' => 'sTimeout',
        'returnCodes' => 'sReturnCodes',
        'packtype' => 'sPackType',
        'hash' => 'sHash',
        'size' => 'sSize',
        'anon3' => 'sAnon3',
        // How many reboot_rerun answers the snapin may get (schema 493).
        // Last, so a headerless CSV keeps the positions it had.
        'rerunLimit' => 'sRerunLimit',
        // What the stored hash of a remote-master snapin was read from
        // (#3259), so an unchanged file is not read again. After rerunLimit,
        // so a headerless CSV keeps the positions it had.
        'fileMtime' => 'sFileMtime',
        'fileSource' => 'sFileSource',
        'allowRemotePull' => 'sAllowRemotePull'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'file'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'hosts',
        'storagegroups',
        'path'
    ];
    /**
     * Stores data into the database.
     *
     * @return bool|object
     */
    public function save()
    {
        if ((int)$this->get('id') < 1) {
            // Creating a snapin never shares it. The API refuses the field
            // (RouteEntityWrite), and an import warns (FOGPage::importText()).
            $this->set('allowRemotePull', 0);
        } elseif ((int)$this->get('allowRemotePull') !== (int)($this->original['allowRemotePull'] ?? 0)) {
            Authorization::assertPermission('snapin.edit', _('Only an editor may share this snapin.'));
        }
        // The file is one plain name inside the node's snapin folder. The
        // replicator copies it as root, so a name like ../../tftpboot/x is
        // refused here (#2336). Checked only for a new row or a changed
        // name, as Image::save() does for its path, so a stored row that
        // has an odd name still saves its other fields.
        $file = (string)$this->get('file');
        if ((int)$this->get('id') < 1
            || !array_key_exists('file', $this->original)
            || (string)$this->original['file'] !== $file
        ) {
            $why = SyncPathRules::snapinFileRefusal($file);
            if (null !== $why) {
                throw new \InvalidArgumentException($why, 400);
            }
        }
        // The name goes into the transfer log name that the lftp script
        // holds, and lftp splits that script at a newline. So a new or a
        // changed name may not have a control character.
        $name = (string)$this->get('name');
        if ((int)$this->get('id') < 1
            || !array_key_exists('name', $this->original)
            || (string)$this->original['name'] !== $name
        ) {
            if (SyncPathRules::hasControlChar($name)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The snapin name %s has a control character.'),
                        addcslashes($name, "\0..\37\177")
                    ),
                    400
                );
            }
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }

        $primary = Route::getIds(
            'snapingroupassociation',
            [
                'snapinID' => $this->get('id'),
                'primary' => 1
            ],
            'storagegroupID'
        );
        $this
            ->assocSetter('Snapin', 'host')
            ->assocSetter('SnapinGroup', 'storagegroup');
        // Restore the flag only for a group that is still associated.
        // setPrimaryGroup() inserts a missing row, so it would put back a
        // primary group that the admin just removed.
        if (count($primary) > 0) {
            $primary = (int)array_shift($primary);
            $kept = array_map('intval', (array)$this->get('storagegroups'));
            if (in_array($primary, $kept, true)) {
                self::setPrimaryGroup($primary, $this->get('id'));
            }
        }
        return $this->load();
    }
    /**
     * Loads hosts.
     *
     * @return void
     */
    protected function loadHosts()
    {
        $this->_loadHostIds(
            'snapinassociation',
            ['snapinID' => $this->get('id')],
            'hostID'
        );
    }
    /**
     * Add hosts to snapin object.
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'hosts',
            (array) $addArray,
            'merge'
        );
    }
    /**
     * Remove hosts from snapin object.
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'hosts',
            (array) $removeArray,
            'diff'
        );
    }
    /**
     * Loads storage groups with this object.
     *
     * @return void
     */
    protected function loadStoragegroups()
    {
        $find = ['snapinID' => $this->get('id')];
        $groups = Route::getIds(
            'snapingroupassociation',
            $find,
            'storagegroupID'
        );
        $this->_holdStorageGroups((array)$groups);
    }
    /**
     * Adds groups to this object.
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->_addStorageGroups((array)$addArray);
    }
    /**
     * Removes groups from this object.
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->_removeStorageGroups((array)$removeArray);
    }
    /**
     * Gets the storage group.
     *
     * @throws Exception
     * @return object
     */
    public function getStorageGroup()
    {
        $groupids = $this->get('storagegroups');
        $count = count($groupids);
        if ($count < 1) {
            $groupids = Route::getIds('storagegroup', false);
            $groupids = [self::minId($groupids)];
            if (count($groupids) < 1) {
                throw new \Exception(_('No viable storage groups found'));
            }
        }
        $primaryGroup = [];
        foreach ($groupids as &$groupid) {
            if (!self::getPrimaryGroup($groupid, $this->get('id'))) {
                continue;
            }
            $primaryGroup[] = $groupid;
            unset($groupid);
        }
        if (count($primaryGroup) < 1) {
            $primaryGroup = self::minId($groupids);
        } else {
            $primaryGroup = array_shift($primaryGroup);
        }

        return new StorageGroup($primaryGroup);
    }
    /**
     * Gets the primary storage group: the lowest group with the flag, else the
     * lowest associated one. Writes nothing.
     *
     * @return StorageGroup
     */
    public function getPrimaryStorageGroup(): StorageGroup
    {
        $groupids = Route::getIds(
            'snapingroupassociation',
            [
                'snapinID' => $this->get('id'),
                'storagegroupID' => $this->get('storagegroups'),
                'primary' => [1]
            ],
            'storagegroupID'
        );
        return new StorageGroup(self::minId($groupids ?: $this->get('storagegroups')));
    }
    /**
     * Gets the snapin's primary group.
     *
     * @param int $groupID  the group id to check
     * @param int $snapinID the snapin id to check
     *
     * @return bool
     */
    public static function getPrimaryGroup($groupID, $snapinID)
    {
        return self::_isPrimaryGroup(
            $groupID,
            $snapinID,
            'snapinID',
            'snapingroupassociation',
            'SnapinGroupAssociation'
        );
    }
    /**
     * The snapins whose primary group is a group.
     *
     * The rule of getPrimaryGroup(), for every snapin of the group in one
     * query: the lowest group with the primary flag, else the lowest one.
     *
     * @param int $groupID The storage group.
     *
     * @return int[] Snapin ids, lowest first.
     */
    public static function primarySnapinIDs(int $groupID): array
    {
        $rows = self::$DB->query(
            'SELECT `a`.`sgaSnapinID` AS `sid` FROM `snapinGroupAssoc` `a` '
            . 'WHERE `a`.`sgaStorageGroupID` = :group '
            . 'AND `a`.`sgaStorageGroupID` = ('
            . 'SELECT `b`.`sgaStorageGroupID` FROM `snapinGroupAssoc` `b` '
            . 'WHERE `b`.`sgaSnapinID` = `a`.`sgaSnapinID` '
            . 'ORDER BY (`b`.`sgaPrimary` = 1) DESC, '
            . '`b`.`sgaStorageGroupID` ASC LIMIT 1) '
            . 'ORDER BY `a`.`sgaSnapinID` ASC',
            [],
            [':group' => $groupID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        return is_array($rows) ? array_map('intval', array_column($rows, 'sid')) : [];
    }
    /**
     * Sets the primary group for the snapin.
     *
     * @param int $groupID  the id to set as primary
     * @param int $snapinID the id to use with primary group
     *
     * @return bool whether every row was written
     */
    public static function setPrimaryGroup($groupID, $snapinID)
    {
        return self::_setPrimaryGroup(
            $groupID,
            $snapinID,
            'snapinID',
            'snapingroupassociation',
            'SnapinGroupAssociation'
        );
    }
    /**
     * Loads the Path as the file for commonality
     * in some methods.
     *
     * @return void
     */
    protected function loadPath()
    {
        $this->set('path', $this->get('file'));

        return $this;
    }
    /**
     * The storage group of a snapin when nobody chose one.
     *
     * @return int The lowest id that the caller may see, or 0 for none.
     */
    public static function defaultStorageGroupID()
    {
        return self::minId(
            array_filter(
                Route::getIds('storagegroup', false),
                static function ($id) {
                    return Authorization::objectInScope('storagegroup', (int)$id);
                }
            )
        );
    }
    /**
     * Validates incoming form data, uploads the file to the Master
     * Storage Node of the chosen Storage Group (when a new file was
     * uploaded), and persists the Snapin row.
     *
     * Shared between SnapinManagement::addPost (UI) and
     * Route::createSnapinWithFile (API). The two callers differ in
     * how they map exceptions to HTTP codes; the helper itself is
     * transport-agnostic. See docs/adr/0001-api-ui-http-status-divergence.md.
     *
     * Exception contract:
     *  - \InvalidArgumentException — bad/missing/duplicate name,
     *    missing file, reserved filename ('ssl'), or upload error
     *  - \RuntimeException — SSH connect, SFTP mkdir, delete, or put
     *    failure; with code 404, a storage group that the user cannot see
     *  - SnapinSaveException — $Snapin->save() returned false after
     *    the file was already on the node (leaves an orphaned file
     *    behind; matches existing UI behavior)
     *
     * Note: when 'snapinfileexist' names a file already on the node,
     * this helper reuses it without checking whether another Snapin
     * references it (overwrite-and-pray). Matches existing UI
     * behavior; not endorsed, but preserved for parity.
     *
     * @param array $post  Sanitized POST data using the UI's field
     *                     names: snapin, description, packtype, rw,
     *                     rwa, storagegroup, snapinfileexist,
     *                     isEnabled, toReplicate, isHidden,
     *                     beforeSoftware, os, timeout, action, args
     * @param array $files $_FILES (looks for 'snapinfile' key)
     * @param array|null $verifiedFile File metadata from an authorized local pick.
     *
     * @return Snapin The newly saved Snapin
     *
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws SnapinSaveException
     * @throws DuplicateKey another snapin row names this uploaded file on
     *                      the group, or a unique key refused the insert
     * @throws SnapinFileProtected a snapin in Recently Deleted needs the file,
     *                             or an old file of its name is being deleted
     */
    public static function uploadAndCreate(array $post, array $files, ?array $verifiedFile = null)
    {
        $snapin = trim((string)($post['snapin'] ?? ''));
        $description = trim((string)($post['description'] ?? ''));
        $packtype = trim((string)($post['packtype'] ?? ''));
        $runWith = trim((string)($post['rw'] ?? ''));
        $runWithArgs = trim((string)($post['rwa'] ?? ''));
        $storagegroup = (int)trim((string)($post['storagegroup'] ?? ''));
        if (!$storagegroup) {
            $storagegroup = self::defaultStorageGroupID();
        }
        $snapinfile = basename(trim((string)($post['snapinfileexist'] ?? '')));
        $uploadfile = '';
        if (!empty($files['snapinfile']['name'])) {
            $uploadfile = basename(trim((string)$files['snapinfile']['name']));
        }
        if ($uploadfile) {
            $snapinfile = $uploadfile;
            // Before the name is used or a node is asked (#3662).
            $error = (int)($files['snapinfile']['error'] ?? UPLOAD_ERR_OK);
            if (UPLOAD_ERR_OK !== $error) {
                throw new \InvalidArgumentException(
                    UploadLimit::errorMessage($error, _('Snapin File'))
                );
            }
        }
        $isEnabled = (int)isset($post['isEnabled']);
        $toReplicate = (int)isset($post['toReplicate']);
        $hide = (int)isset($post['isHidden']);
        $beforeSoftware = (int)isset($post['beforeSoftware']);
        $os = self::cleanOS($post['os'] ?? '');
        $action = trim((string)($post['action'] ?? ''));
        $args = trim((string)($post['args'] ?? ''));
        $timeout = trim((string)($post['timeout'] ?? ''));
        $returnCodes = trim((string)($post['returnCodes'] ?? ''));
        $rerunLimit = self::parseRerunLimit($post['rerunLimit'] ?? '');

        if ((new SnapinManager())->exists($snapin)) {
            throw new \InvalidArgumentException(
                _('A snapin already exists with this name!')
            );
        }
        if (!$snapinfile) {
            throw new \InvalidArgumentException(
                sprintf(
                    '%s, %s, %s!',
                    _('A file'),
                    _('either already selected or uploaded'),
                    _('must be specified')
                )
            );
        }
        // Single chokepoint for both the uploaded name and the
        // 'snapinfileexist' selection -- they merge into $snapinfile
        // above, so the helper's reserved-name and dot rejection cover
        // both. Was an open-coded copy of the 'ssl' check plus the
        // normalization regex, which let '.' through (035 / 2.3.1).
        $snapinfile = self::sanitizeSnapinFileName($snapinfile);
        $StorageGroup = new StorageGroup($storagegroup);
        // The body names the group, so the router does not check it. A hidden
        // group gets the answer of a missing one (#4165).
        $hidden = StoragePools::hiddenGroup([$storagegroup]);
        if (!$StorageGroup->isValid() || 'storagegroup' === ($hidden[0] ?? '')) {
            throw new \InvalidArgumentException(
                _('A referenced object does not exist.')
            );
        }
        // Before a node is asked: the master node too.
        if (null !== $hidden) {
            StoragePools::assertGroupsSeen([$storagegroup]);
        }
        $StorageNode = $verifiedFile === null ? $StorageGroup->getMasterStorageNode() : null;
        if ($uploadfile) {
            // Scorecard row 22: another snapin row that names this file on
            // this group owns the bytes at $dest. Refuse before any node
            // call, as the 409 a unique key gives. `sName` is the only
            // unique key of `snapins` (`sFilePath` has none), so this check
            // is what produces the 409 for a shared file name.
            // A group with any node at the same IP and snapin path as this
            // upload's node is the same place, so it counts too.
            self::assertFileFree($snapinfile, $storagegroup, $StorageNode, 'file');
        }
        $src = sprintf(
            '%s/%s',
            dirname($files['snapinfile']['tmp_name'] ?? ''),
            basename($files['snapinfile']['tmp_name'] ?? '')
        );
        $dest = $StorageNode === null ? '' : sprintf(
            '/%s/%s',
            trim($StorageNode->get('snapinpath'), '/'),
            $snapinfile
        );
        set_time_limit(0);
        // A remote pick supplies metadata only after checking and placing the
        // file locally. Its transaction owns publication and rollback.
        $hash = $verifiedFile['sha512'] ?? '';
        $size = $verifiedFile['size'] ?? 0;
        $tmp = '';
        if ($uploadfile) {
            $hash = hash_file('sha512', $src);
            $size = self::getFilesize($src);
            if (!self::_connectSftp($StorageNode)) {
                throw new \RuntimeException(
                    sprintf(
                        '%s: %s: %s',
                        _('Storage Node'),
                        $StorageNode->get('ip'),
                        self::$FOGSSH->failureText(_('SSH Connection has failed') . '.')
                    )
                );
            }
            $rdir = $StorageNode->get('snapinpath');
            if (!self::$FOGSSH->exists($rdir)) {
                if (false === self::$FOGSSH->sftp_mkdir($rdir)) {
                    throw new \RuntimeException(
                        _('Failed to add snapin')
                        . ' ' . $rdir . ' '
                        . _('does not exist and cannot be created')
                    );
                }
            }
            // Scorecard row 22: upload under a temporary name. The file
            // at $dest is never unlinked first; the temporary file takes
            // its place only after the insert succeeds.
            $tmp = $dest . '.fogupload-' . bin2hex(random_bytes(6));
            try {
                self::assertNotFolder($dest);
                self::$FOGSSH->put($src, $tmp);
                // The transfer can take minutes, so ask again.
                self::assertFileFree($snapinfile, $storagegroup, $StorageNode, 'file');
                self::takeBackDeletes([$snapinfile], $storagegroup, $StorageNode);
            } catch (\Throwable $e) {
                self::_removeTempFile($StorageNode, $tmp, true);
                throw $e;
            }
            self::$FOGSSH->disconnect();
        }
        $Snapin = (new Snapin())
            ->set('name', $snapin)
            ->set('description', $description)
            ->set('packtype', $packtype)
            ->set('file', $snapinfile)
            ->set('hash', $hash)
            ->set('size', $size)
            ->set('args', $args)
            ->set('reboot', $action == 'reboot')
            ->set('shutdown', $action == 'shutdown')
            ->set('runWith', $runWith)
            ->set('runWithArgs', $runWithArgs)
            ->set('isEnabled', $isEnabled)
            ->set('toReplicate', $toReplicate)
            ->set('hide', $hide)
            ->set('beforeSoftware', $beforeSoftware)
            ->set('os', $os)
            ->set('timeout', $timeout)
            ->set('returnCodes', $returnCodes)
            ->set('rerunLimit', $rerunLimit)
            ->addGroup($storagegroup);
        // #2756: no overwrite. The name was checked above, so a duplicate
        // here is a race or another unique key. The upload is on the node
        // under its temporary name only: take that off, so a refused create
        // leaves nothing behind and no other file is touched.
        $Snapin->plainInsert();
        try {
            $saved = $Snapin->save();
        } catch (\Throwable $e) {
            if ($uploadfile) {
                self::_removeTempFile($StorageNode, $tmp);
            }
            throw $e;
        }
        if (!$saved) {
            if ($uploadfile) {
                self::_removeTempFile($StorageNode, $tmp);
            }
            throw new SnapinSaveException(_('Add snapin failed!'));
        }
        if ($uploadfile) {
            try {
                // The same check again: a remote pick or another create can
                // take the name while this file uploads, and the move would
                // replace its file (#3089).
                if (self::fileNamedAtLocation($snapinfile, $storagegroup, $StorageNode, (int)$Snapin->get('id'))) {
                    throw new DuplicateKey('snapins', 'sFilePath', ['sFilePath'], ['file']);
                }
                self::_moveIntoPlace($StorageNode, $tmp, $dest);
            } catch (\Throwable $e) {
                // A row with no file at its name and no primary group is
                // worse than no row: take the row and the temporary file
                // off, then answer the error.
                $Snapin->destroy();
                self::_removeTempFile($StorageNode, $tmp);
                throw $e;
            }
        }
        self::setPrimaryGroup($storagegroup, $Snapin->get('id'));
        return $Snapin;
    }
    /**
     * Whether a snapin row names a file where an upload would put it. A row
     * counts when it is on the same storage group, or on a group any of whose
     * nodes (master or not, enabled or not) has the same IP and the same
     * snapin path as the upload's node.
     *
     * Every snapin row counts, whoever asks. The rows are read with a direct
     * query, not Route::getIds(), which narrows to the caller's sites: a
     * site-restricted caller must not overwrite a file that a snapin it
     * cannot see names. A failed read refuses (fails closed).
     *
     * @param string $snapinfile   the sanitized file name
     * @param int    $storagegroup the group the upload goes to
     * @param object $StorageNode  that group's master node
     * @param int    $exceptId     a snapin id that does not count (the snapin
     *                             being edited, which may re-upload its own
     *                             file name); 0 excludes nothing
     *
     * @return bool
     */
    public static function fileNamedAtLocation($snapinfile, $storagegroup, $StorageNode, $exceptId = 0)
    {
        $ip = (string)$StorageNode->get('ip');
        $path = trim((string)$StorageNode->get('snapinpath'), '/');
        try {
            // One statement, no Route call and no node ping. A snapin with no
            // group row is on the lowest group id, as loadStoragegroups()
            // reads it. A group's location is any node of it, enabled or
            // not: getMasterStorageNode() falls back to another member when
            // no master is online, so a group with no enabled master can
            // still be the upload's place (a 409 is the safe side).
            $statement = self::$DB->link()->prepare(
                'SELECT COUNT(*) FROM `snapins` `s` '
                . 'LEFT JOIN `snapinGroupAssoc` `sga` '
                . 'ON `sga`.`sgaSnapinID` = `s`.`sID` '
                . 'WHERE `s`.`sFilePath` = :file AND `s`.`sID` <> :self AND ('
                . 'COALESCE(`sga`.`sgaStorageGroupID`, '
                . '(SELECT MIN(`ngID`) FROM `nfsGroups`)) = :group '
                . 'OR EXISTS (SELECT 1 FROM `nfsGroupMembers` `n` '
                . 'WHERE `n`.`ngmGroupID` = COALESCE(`sga`.`sgaStorageGroupID`, '
                . '(SELECT MIN(`ngID`) FROM `nfsGroups`)) '
                . 'AND `n`.`ngmHostname` = :ip '
                . "AND TRIM(BOTH '/' FROM `n`.`ngmSnapinPath`) = :path))"
            );
            $statement->execute(
                [
                    ':file' => (string)$snapinfile,
                    ':self' => (int)$exceptId,
                    ':group' => (int)$storagegroup,
                    ':ip' => $ip,
                    ':path' => $path
                ]
            );
            $count = (int)$statement->fetchColumn();
            $statement->closeCursor();
        } catch (\Throwable $e) {
            // The caller says that the file name is taken, so the real cause
            // is only here.
            self::logFault(sprintf('Check of the snapin file %s: %s', $snapinfile, $e->getMessage()));
            return true;
        }
        return $count > 0;
    }
    /**
     * Cancels the queued deletes of files that an upload puts in place now, so
     * that the delete of an older snapin never removes the new file. Call it
     * when the files are on the node under a temporary name: a node that does
     * not answer then keeps the queued delete.
     *
     * @param string[] $files        the sanitized file names
     * @param int      $storagegroup the group the upload goes to
     * @param object   $StorageNode  the node the upload goes to
     *
     * @throws SnapinFileProtected code 409 when FOG deletes one of the old
     *                             files now, or when Recently Deleted holds a
     *                             delete of one
     *
     * @return void
     */
    public static function takeBackDeletes(array $files, int $storagegroup, $StorageNode): void
    {
        $places = StoragePaths::snapinPlaces(
            (object)[
                'id' => (int)$StorageNode->get('id'),
                'name' => (string)$StorageNode->get('name'),
                'ip' => (string)$StorageNode->get('ip'),
                'storagegroupID' => $storagegroup,
                'ftppath' => (string)$StorageNode->get('ftppath'),
                'snapinpath' => (string)$StorageNode->get('snapinpath')
            ]
        );
        $queue = new FileDeleteQueueManager();
        $groups = array_column($places, 0);
        $heldFile = $queue->heldSnapinFile($files, $groups);
        if (null !== $heldFile) {
            throw new SnapinFileProtected(
                sprintf(
                    _('A snapin in Recently Deleted still needs the file %s. Delete it there for good, or use another file name. If you do not see it there, ask an administrator. The file is not replaced.'),
                    $heldFile
                ),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $busyFile = $queue->releaseSnapinFiles($files, $groups);
        if (null !== $busyFile) {
            throw new SnapinFileProtected(
                sprintf(
                    _('The storage server is deleting an old file with the name %s now. Try again later.'),
                    $busyFile
                ),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Refuses an upload that would replace a file that another snapin needs:
     * a live one, or one in Recently Deleted (#3910). A restore of the deleted
     * one would run the wrong file on the hosts.
     *
     * Each writer of a snapin file asks this before it calls the node, and
     * again right before it replaces the file.
     *
     * @param string $snapinfile   the sanitized file name
     * @param int    $storagegroup the group the upload goes to
     * @param object $StorageNode  the node the upload goes to
     * @param string $field        the field that a DuplicateKey names
     * @param int    $exceptId     a live snapin that does not count, as for
     *                             fileNamedAtLocation()
     *
     * @throws DuplicateKey        a snapin names the file there
     * @throws SnapinFileProtected code 409: a snapin in Recently Deleted needs
     *                             the file, or nobody can tell
     *
     * @return void
     */
    public static function assertFileFree(
        string $snapinfile,
        int $storagegroup,
        $StorageNode,
        string $field,
        int $exceptId = 0
    ): void {
        $assertNotNamed = static function () use ($snapinfile, $storagegroup, $StorageNode, $field, $exceptId): void {
            if (self::fileNamedAtLocation($snapinfile, $storagegroup, $StorageNode, $exceptId)) {
                throw new DuplicateKey('snapins', 'sFilePath', ['sFilePath'], [$field]);
            }
        };
        $assertNotNamed();
        $why = self::_deletedFileRefusal($snapinfile, $storagegroup, $StorageNode);
        if (null !== $why) {
            throw new SnapinFileProtected($why, HTTPResponseCodes::HTTP_CONFLICT);
        }
        // A restore between the two reads is in neither, so read again.
        $assertNotNamed();
    }
    /**
     * Refuses an upload with the name of a folder on the node (#3910). An
     * upload moves what has its name aside, and a folder can hold the snapin
     * files of another storage group. The connection to the node is open.
     *
     * @param string $dest the remote final path
     *
     * @throws \InvalidArgumentException when a folder has this name
     *
     * @return void
     */
    public static function assertNotFolder(string $dest): void
    {
        if (self::$FOGSSH->isFolder($dest)) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The snapin folder on the storage node has a folder with the name %s. Use another file name. Nothing is replaced.'),
                    basename($dest)
                )
            );
        }
    }
    /**
     * Says why an upload may not write a file: a snapin in Recently Deleted
     * still needs it at the place where it goes (#3910). The rule is the one
     * of FOGService::replicateItems() for a copy to another node.
     *
     * A check that fails refuses too. An entry whose file nobody can know does
     * not: it would refuse every upload. The FOG error log names it.
     *
     * @param string $snapinfile   the sanitized file name
     * @param int    $storagegroup the group the upload goes to
     * @param object $StorageNode  the node the upload goes to
     *
     * @return string|null the text for the user; null when nothing needs it
     */
    private static function _deletedFileRefusal(string $snapinfile, int $storagegroup, $StorageNode): ?string
    {
        $target = (object)[
            'id' => (int)$StorageNode->get('id'),
            'name' => (string)$StorageNode->get('name'),
            'ip' => (string)$StorageNode->get('ip'),
            'storagegroupID' => $storagegroup,
            'ftppath' => (string)$StorageNode->get('ftppath'),
            'snapinpath' => (string)$StorageNode->get('snapinpath')
        ];
        $binNeeds = [];
        try {
            // Most files are in no entry: then the places are not read.
            $places = RecycleBin::itemNeedsPath('snapin', $snapinfile, $binNeeds, true)
                ? StoragePaths::snapinPlaces($target)
                : [];
            foreach ($places as list($group, $ip, $folder)) {
                $need = RecycleBin::itemNeedingAt('snapin', $snapinfile, $group, $ip, $folder, $binNeeds, true);
                if (null === $need) {
                    continue;
                }
                // The rule of RecycleBin::listObjects(): who sees the entry.
                return Authorization::can('snapin.view') && Authorization::archivedObjectInScope('snapin', $need['id'], [])
                    ? sprintf(
                        _('The snapin "%1$s" in Recently Deleted still needs the file %2$s. Delete it there for good, or use another file name. The file is not replaced.'),
                        $need['name'],
                        $snapinfile
                    )
                    : sprintf(
                        _('A snapin in Recently Deleted still needs the file %s. Delete it there for good, or use another file name. If you do not see it there, ask an administrator. The file is not replaced.'),
                        $snapinfile
                    );
            }
        } catch (\Throwable $e) {
            self::logFault(sprintf('Check of Recently Deleted for the snapin file %s: %s', $snapinfile, $e->getMessage()));
            return sprintf(
                _('FOG could not check whether a snapin in Recently Deleted needs the file %s. The FOG error log has the cause. The file is not replaced.'),
                $snapinfile
            );
        }
        return null;
    }
    /**
     * Finds another snapin that names a file where a replication would put it.
     *
     * fileNamedAtLocation() is the write-time rule: it guards the place an
     * upload goes to. This is the replication rule (#2926): Storage Sync
     * copies a snapin's file into every other group of the snapin, and it
     * must not replace a file that another snapin names there and gets from
     * somewhere else. The other snapin counts when it names the same file,
     * is on the target node's group (or on a group with a node at the same
     * address and snapin path), and does not take the file from this push:
     * on the group pass its primary group is not the source group; on the
     * node pass it is not on the source group. A snapin with no group row
     * is on the lowest group id. Disabled, hidden and other-site snapins
     * count. A snapin with the same non-empty hash is no conflict: the bytes
     * are the same. A failed read throws, so the caller refuses.
     *
     * @param string $file          the file the push would write
     * @param int    $snapinId      the snapin being pushed
     * @param string $hash          that snapin's hash
     * @param int    $sourceGroupId the group the push comes from
     * @param bool   $groupPass     true for a group pass, false for a node pass
     * @param int    $targetGroupId the target node's group
     * @param string $targetIp      the target node's address
     * @param string $targetPath    the target's snapin path, trimmed of '/'
     *
     * @return array|null ['id' => int, 'name' => string] of the lowest
     *                    conflicting snapin, or null
     */
    public static function replicaOwner(
        string $file,
        int $snapinId,
        string $hash,
        int $sourceGroupId,
        bool $groupPass,
        int $targetGroupId,
        string $targetIp,
        string $targetPath
    ): ?array {
        // The lowest group id: where a snapin with no group row lives.
        $lowest = '(SELECT MIN(`ngID`) FROM `nfsGroups`)';
        // The primary group: the sgaPrimary row, else the lowest associated
        // group, else the lowest group. Read only, unlike getPrimaryGroup().
        $primary = 'COALESCE('
            . '(SELECT `p`.`sgaStorageGroupID` FROM `snapinGroupAssoc` `p` '
            . "WHERE `p`.`sgaSnapinID` = `s`.`sID` AND `p`.`sgaPrimary` = 1 "
            . 'ORDER BY `p`.`sgaStorageGroupID` LIMIT 1), '
            . '(SELECT MIN(`p`.`sgaStorageGroupID`) FROM `snapinGroupAssoc` `p` '
            . 'WHERE `p`.`sgaSnapinID` = `s`.`sID`), '
            . $lowest . ')';
        if ($groupPass) {
            $fromElsewhere = $primary . ' <> :src1';
        } else {
            $fromElsewhere = 'NOT (EXISTS (SELECT 1 FROM `snapinGroupAssoc` `o` '
                . 'WHERE `o`.`sgaSnapinID` = `s`.`sID` '
                . 'AND `o`.`sgaStorageGroupID` = :src1) '
                . 'OR (NOT EXISTS (SELECT 1 FROM `snapinGroupAssoc` `o` '
                . 'WHERE `o`.`sgaSnapinID` = `s`.`sID`) AND ' . $lowest . ' = :src2))';
        }
        // PDO cannot reuse a name when prepares are not emulated.
        $bind = [
            ':file' => $file,
            ':self' => $snapinId,
            ':hash1' => $hash,
            ':hash2' => $hash,
            ':group' => $targetGroupId,
            ':ip' => $targetIp,
            ':path' => $targetPath,
            ':src1' => $sourceGroupId
        ];
        if (!$groupPass) {
            $bind[':src2'] = $sourceGroupId;
        }
        $statement = self::$DB->link()->prepare(
            'SELECT `s`.`sID`, `s`.`sName` FROM `snapins` `s` '
            . 'LEFT JOIN `snapinGroupAssoc` `sga` '
            . 'ON `sga`.`sgaSnapinID` = `s`.`sID` '
            . 'WHERE `s`.`sFilePath` = :file AND `s`.`sID` <> :self '
            . "AND (:hash1 = '' OR COALESCE(`s`.`sHash`, '') = '' "
            . 'OR `s`.`sHash` <> :hash2) '
            . 'AND (COALESCE(`sga`.`sgaStorageGroupID`, ' . $lowest . ') = :group '
            . 'OR EXISTS (SELECT 1 FROM `nfsGroupMembers` `n` '
            . 'WHERE `n`.`ngmGroupID` = COALESCE(`sga`.`sgaStorageGroupID`, '
            . $lowest . ') '
            . 'AND `n`.`ngmHostname` = :ip '
            . "AND TRIM(BOTH '/' FROM `n`.`ngmSnapinPath`) = :path)) "
            . 'AND ' . $fromElsewhere . ' '
            . 'ORDER BY `s`.`sID` LIMIT 1'
        );
        $statement->execute($bind);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (!$row) {
            return null;
        }
        return ['id' => (int)$row['sID'], 'name' => (string)$row['sName']];
    }
    /**
     * Finds another snapin that names a file at a node's location (#2949).
     *
     * FOGFileDeleter asks this before it deletes a snapin file on a node. It
     * is the location part of fileNamedAtLocation() (the write-time rule) and
     * of replicaOwner() (the replication rule), with the same SQL shape: the
     * other snapin counts when it names the same file and is on the node's
     * group, or on a group with a node at the same address and snapin path. A
     * snapin with no group row is on the lowest group id. Every snapin row
     * counts: disabled, hidden, any site. The same hash is no exemption: the
     * delete removes the shared bytes. A failed read throws, so the caller
     * refuses (fails closed). Letter case does not matter: see plainPath().
     *
     * @param string $file     the file the delete would remove
     * @param int    $exceptId a snapin id that does not count (the deleted
     *                         snapin); 0 excludes nothing
     * @param int    $groupId  the node's group
     * @param string $ip       the node's address
     * @param string $path     the node's snapin path, trimmed of '/'
     *
     * @return array|null ['id' => int, 'name' => string] of the lowest match,
     *                    or null
     */
    public static function fileNamedByOtherAt(
        string $file,
        int $exceptId,
        int $groupId,
        string $ip,
        string $path
    ): ?array {
        $file = StorageNode::plainPath($file);
        foreach (StorageNode::itemsAt('snapin', $groupId, $ip, $path) as $row) {
            if ($file === $row['path'] && $exceptId !== $row['id']) {
                return ['id' => $row['id'], 'name' => $row['name']];
            }
        }
        return null;
    }
    /**
     * Finds a snapin that names a file, on any storage group (#4176).
     *
     * FOGFileDeleter asks this after fileNamedByOtherAt(), which answers for
     * one address. Two nodes with different addresses can use one share, and
     * nothing in the database says so. So it compares only the names. Uploads
     * and edits keep their rules: see fileNamedAtLocation().
     *
     * @param string $file the file the delete would remove
     *
     * @throws \PDOException when the read fails, so the caller keeps the file
     *
     * @return array|null ['id' => int, 'name' => string, 'file' => string, as
     *                    stored] of the lowest snapin ID, or null
     */
    public static function fileNamedAnywhere(string $file): ?array
    {
        $file = StorageNode::plainPath($file);
        $rows = self::$DB->link()->query('SELECT `sID`, `sName`, `sFilePath` FROM `snapins` ORDER BY `sID`');
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $theirs)) {
            if ($file === StorageNode::plainPath((string)$theirs)) {
                return ['id' => (int)$id, 'name' => (string)$name, 'file' => (string)$theirs];
            }
        }
        return null;
    }
    /**
     * Removes the temporary file uploadAndCreate() put on a node, after its
     * create was refused or failed. Best effort: the refusal is the answer.
     * The path is the temporary name only, never a file a snapin row owns.
     *
     * @param object $StorageNode the node the file went to
     * @param string $tmp         the remote temporary path
     * @param bool   $connected   whether the SFTP connection is open
     *
     * @return void
     */
    private static function _removeTempFile($StorageNode, $tmp, $connected = false)
    {
        try {
            if (!$connected && !self::_connectSftp($StorageNode)) {
                throw new \RuntimeException(self::$FOGSSH->failureText('the SSH connection failed'));
            }
        } catch (\Throwable $e) {
            self::_logUploadTemp($StorageNode, $tmp, $e->getMessage());
            return;
        }
        self::removeUploadTemp($StorageNode, $tmp);
        self::$FOGSSH->disconnect();
    }
    /**
     * Removes the temporary file of an upload from the storage node, on the
     * open connection.
     *
     * It never throws, so the caller can report its own error and close the
     * session. A file that stays on the node is logged; a file that is not
     * there is no failure.
     *
     * @param object $StorageNode the node the file went to
     * @param string $tmp         the path of the temporary file
     *
     * @return void
     */
    public static function removeUploadTemp($StorageNode, string $tmp): void
    {
        $why = FOGSSH::whyStillThere(self::$FOGSSH, $tmp);
        if (null !== $why) {
            self::_logUploadTemp($StorageNode, $tmp, $why);
        }
    }
    /**
     * Logs a temporary file that stays on a node. error_log(), not
     * self::error(): FOG_LOG_ERROR turns that one off by default.
     *
     * @param object $StorageNode the node the file is on
     * @param string $tmp         the path of the temporary file
     * @param string $why         the error, '' when there is no text
     *
     * @return void
     */
    private static function _logUploadTemp($StorageNode, string $tmp, string $why): void
    {
        error_log(
            sprintf(
                'FOG: the temporary file of a snapin upload could not be removed'
                . ' from the storage node %s: it remains at %s%s',
                $StorageNode->get('name'),
                $tmp,
                '' === $why ? '' : ': ' . $why
            )
        );
    }
    /**
     * Removes the old file that was moved aside, after the new one took its
     * name, on the open connection.
     *
     * It never throws: the row is saved and the new file is in place, so the
     * save is a success. A file that stays on the node is logged; a file that
     * is not there is no failure.
     *
     * @param object $StorageNode the node the file is on
     * @param string $aside       the path the old file moved to
     *
     * @return void
     */
    public static function removeReplacedFile($StorageNode, string $aside): void
    {
        $why = FOGSSH::whyStillThere(self::$FOGSSH, $aside);
        if (null === $why) {
            return;
        }
        error_log(
            sprintf(
                'FOG: a replaced snapin file could not be removed from the'
                . ' storage node %s: it remains at %s: %s',
                $StorageNode->get('name'),
                $aside,
                $why
            )
        );
    }
    /**
     * Logs an uploaded file that could not take its name and stays on the
     * node. Nothing is logged when it is gone from its temporary name.
     *
     * @param object $StorageNode the node the file is on
     * @param string $tmp         the temporary path of the upload
     * @param string $why         the cause
     *
     * @return void
     */
    public static function logKeptUpload($StorageNode, string $tmp, string $why): void
    {
        try {
            if (self::$FOGSSH->isGone($tmp)) {
                return;
            }
        } catch (\Throwable $e) {
            // Not known to be gone, so it is logged.
        }
        error_log(
            sprintf(
                'FOG: an uploaded snapin file could not be moved into place on'
                . ' the storage node %s: it remains at %s: %s',
                $StorageNode->get('name'),
                $tmp,
                $why
            )
        );
    }
    /**
     * Moves the current file aside, on the open connection. A move that the
     * node made and then reported as failed is undone, so the row does not
     * name a file that is only at $aside.
     *
     * @param object $StorageNode the node the file is on
     * @param string $dest        the path the row names
     * @param string $aside       the path to move it to
     *
     * @throws \Throwable what the rename throws
     *
     * @return bool whether the node said that the file moved
     */
    public static function moveAside($StorageNode, string $dest, string $aside): bool
    {
        try {
            if (self::$FOGSSH->sftp_rename($dest, $aside)) {
                return true;
            }
        } catch (\Throwable $e) {
            self::_undoMoveAside($StorageNode, $aside, $dest, $e->getMessage());
            throw $e;
        }
        self::_undoMoveAside($StorageNode, $aside, $dest, 'the move aside answered false');
        return false;
    }
    /**
     * After a failed move aside: nothing to do when the file is not at $aside.
     *
     * @param object $StorageNode the node the file is on
     * @param string $aside       the path the move named
     * @param string $dest        the path the row names
     * @param string $why         the cause
     *
     * @return void
     */
    private static function _undoMoveAside($StorageNode, string $aside, string $dest, string $why): void
    {
        try {
            if (self::$FOGSSH->isGone($aside)) {
                return;
            }
        } catch (\Throwable $e) {
            // Not known, so the file can be there.
        }
        self::restoreAfterThrow($StorageNode, $aside, $dest, $why);
    }
    /**
     * Renames the old file that was moved aside back to its name, on the open
     * connection, and logs a failure. It never throws, so the caller reports
     * its own error.
     *
     * @param object $StorageNode the node the file is on
     * @param string $aside       the path the old file moved to
     * @param string $dest        the path the row names
     *
     * @return bool whether the file went back
     */
    public static function restoreReplacedFile($StorageNode, string $aside, string $dest): bool
    {
        $why = 'the rename answered false';
        try {
            if (self::$FOGSSH->sftp_rename($aside, $dest)) {
                return true;
            }
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }
        self::_logStrandedFile($StorageNode, $aside, $dest, $why);
        return false;
    }
    /**
     * After a move that threw or cannot be trusted: puts the old file back when
     * nothing is at $dest. When a file is there, or FOG cannot tell, the old
     * one stays where it is and the log names both paths. It never throws, so
     * the caller reports the first error.
     *
     * @param object $StorageNode the node the file is on
     * @param string $aside       the path the old file moved to
     * @param string $dest        the path the row names
     * @param string $why         the first error
     *
     * @return void
     */
    public static function restoreAfterThrow($StorageNode, string $aside, string $dest, string $why): void
    {
        $stays = FOGSSH::whyNotBack(self::$FOGSSH, $dest);
        if (null === $stays) {
            self::restoreReplacedFile($StorageNode, $aside, $dest);
            return;
        }
        self::_logStrandedFile($StorageNode, $aside, $dest, $why . ' (not renamed back: ' . $stays . ')');
    }
    /**
     * Logs an old file that stays under its moved-aside name, while the row
     * names $dest.
     *
     * @param object $StorageNode the node the file is on
     * @param string $aside       the path the old file moved to
     * @param string $dest        the path the row names
     * @param string $why         the cause
     *
     * @return void
     */
    private static function _logStrandedFile($StorageNode, string $aside, string $dest, string $why): void
    {
        error_log(
            sprintf(
                'FOG: the replaced snapin file could not be put back on the'
                . ' storage node %s: it remains at %s, expected at %s: %s',
                $StorageNode->get('name'),
                $aside,
                $dest,
                $why
            )
        );
    }
    /**
     * Renames the temporary upload to its final name, after the row was saved.
     * A file already at the final name (no snapin row on this group names
     * it) moves aside first and goes only once the rename succeeded; on a
     * failed rename it moves back.
     *
     * @param object $StorageNode the node the file went to
     * @param string $tmp         the remote temporary path
     * @param string $dest        the remote final path
     *
     * @throws \RuntimeException when the file cannot be put in place
     *
     * @return void
     */
    private static function _moveIntoPlace($StorageNode, $tmp, $dest)
    {
        if (!self::_connectSftp($StorageNode)) {
            throw self::_notInPlace($dest, self::$FOGSSH->failureText(''));
        }
        try {
            self::_replaceFile($StorageNode, $tmp, $dest);
        } finally {
            self::$FOGSSH->disconnect();
        }
    }
    /**
     * The renames of _moveIntoPlace(), on the open connection.
     *
     * @param object $StorageNode the node, for the log
     * @param string $tmp         the remote temporary path
     * @param string $dest        the remote final path
     *
     * @throws \RuntimeException when the file cannot be put in place
     *
     * @return void
     */
    private static function _replaceFile($StorageNode, string $tmp, string $dest): void
    {
        $aside = null;
        if (self::$FOGSSH->exists($dest)) {
            $aside = $dest . '.fogold-' . bin2hex(random_bytes(6));
            if (!self::moveAside($StorageNode, $dest, $aside)) {
                throw self::_notInPlace($dest);
            }
        }
        try {
            $moved = self::$FOGSSH->sftp_rename($tmp, $dest);
        } catch (\Throwable $e) {
            if (null !== $aside) {
                self::restoreAfterThrow($StorageNode, $aside, $dest, $e->getMessage());
            }
            throw $e;
        }
        if (!$moved) {
            if (null !== $aside) {
                self::restoreReplacedFile($StorageNode, $aside, $dest);
            }
            throw self::_notInPlace($dest);
        }
        if (null !== $aside) {
            self::removeReplacedFile($StorageNode, $aside);
        }
    }
    /** The error for an upload that cannot take its final name. */
    private static function _notInPlace(string $dest, string $why = ''): \RuntimeException
    {
        return new \RuntimeException(
            sprintf(
                _('Failed to move the uploaded snapin file into place: %s'),
                basename($dest)
            ) . ('' === $why ? '' : '. ' . $why)
        );
    }
    /**
     * Opens the SSH connection to a node and starts SFTP on it. The one
     * connection setup that uploadAndCreate(), _removeTempFile() and
     * _moveIntoPlace() share.
     *
     * @param object $StorageNode the node
     *
     * @return bool whether the connection opened
     */
    private static function _connectSftp($StorageNode)
    {
        self::$FOGSSH->username = $StorageNode->get('user');
        self::$FOGSSH->password = $StorageNode->get('pass');
        self::$FOGSSH->host = $StorageNode->get('ip');
        // The node's own ssh port, not only FOG_SSH_PORT (forum 18303).
        if (!self::$FOGSSH->connect('', $StorageNode->sshPort())) {
            return false;
        }
        self::$FOGSSH->sftp();
        return true;
    }
    /**
     * Validates a Max reboot re-runs value. The one check for the create
     * form, the edit form and the REST create and edit.
     *
     * @param mixed $value the posted value; empty means the default
     *
     * @throws \InvalidArgumentException 400 when it is not a whole number
     *                                   in REBOOT_RERUNS_MIN..MAX
     *
     * @return int the limit
     */
    public static function parseRerunLimit($value)
    {
        $refusal = new \InvalidArgumentException(
            sprintf(
                _('Max reboot re-runs must be a whole number from %d to %d.'),
                self::REBOOT_RERUNS_MIN,
                self::REBOOT_RERUNS_MAX
            ),
            400
        );
        if (null === $value) {
            return self::REBOOT_RERUNS_DEFAULT;
        }
        if (!is_scalar($value) || is_bool($value)) {
            throw $refusal;
        }
        $value = trim((string)$value);
        if ('' === $value) {
            return self::REBOOT_RERUNS_DEFAULT;
        }
        if (!preg_match('/^[0-9]+$/', $value)
            || (int)$value < self::REBOOT_RERUNS_MIN
            || (int)$value > self::REBOOT_RERUNS_MAX
        ) {
            throw $refusal;
        }
        return (int)$value;
    }
    /**
     * How many times a task of this snapin may go again after a reboot.
     * The column default gives the default to a row that predates the field.
     * A stored value outside the range (a hand-edited row) is held to it.
     *
     * @return int REBOOT_RERUNS_MIN to REBOOT_RERUNS_MAX
     */
    public function rerunLimit()
    {
        $limit = (int)$this->get('rerunLimit');
        if ($limit <= 0) {
            return self::REBOOT_RERUNS_DEFAULT;
        }
        return max(
            self::REBOOT_RERUNS_MIN,
            min(self::REBOOT_RERUNS_MAX, $limit)
        );
    }
    /**
     * Rejects reserved snapin filenames and returns a filesystem-safe
     * basename. The 'ssl' substring is reserved for FOG's own SSL
     * material under the snapin path; allowing it would let an upload
     * shadow or clobber a cert/key.
     *
     * '.' and '..' are rejected outright: they survive basename() and
     * the [^-\w.] normalization below untouched, so a snapin filename
     * of '.' made $dest the snapin directory itself. FOGSSH::delete()
     * then fell back to its recursive branch and unlinked every snapin
     * payload on the group's master node. Rejecting exactly '', '.'
     * and '..' is sufficient -- after normalization no other value can
     * contain a path separator, so no other value can name anything
     * but a file inside the snapin directory.
     * Reported by Aisle Research (035 / 2.3.1).
     *
     * @param string $basename The candidate basename (already
     *                         basename()'d by the caller)
     *
     * @return string Sanitized basename
     *
     * @throws \InvalidArgumentException If $basename matches the
     *                                   reserved 'ssl' pattern, or
     *                                   normalizes to '', '.' or '..'
     */
    public static function sanitizeSnapinFileName(string $basename): string
    {
        if (preg_match('#ssl#i', $basename)) {
            throw new \InvalidArgumentException(
                sprintf(
                    '%s, %s.',
                    _('Please choose a different name'),
                    _('this one is reserved for FOG')
                )
            );
        }
        $basename = preg_replace('/[^\-\w\.]+/', '_', $basename);
        if ('' === $basename
            || '.' === $basename
            || '..' === $basename
            || SyncPathRules::SNAPIN_PICK_STAGE === $basename
        ) {
            throw new \InvalidArgumentException(
                _('Invalid snapin filename')
            );
        }
        return $basename;
    }
    /**
     * Transfers one or more uploaded files to a Storage Node's snapin
     * path over SFTP. Pure transport — no Snapin DB rows are created
     * or modified. Companion to Route::uploadSnapinFiles, which
     * normally targets the Master Node of a Storage Group so the
     * FOGSyncReplicator can propagate from there.
     *
     * All files are validated up front; the SFTP session is opened
     * once, used for every transfer, then closed in a finally so
     * the connection doesn't leak on a partial failure.
     *
     * Collision policy (scorecard row 62): a file that a snapin row names
     * at this place is refused with DuplicateKey, by the same rule as
     * uploadAndCreate() (row 22, fileNamedAtLocation()). A file that a snapin
     * in Recently Deleted needs is refused in the same way (#3910). Every
     * name is checked before the node is called. The files then go to
     * temporary names, and every name is checked again before the first one
     * takes its place, so one refused file means no file is changed. A file
     * at that name that no snapin needs is overwritten.
     *
     * @param StorageNode $StorageNode The destination node
     * @param array       $filesArray  $_FILES['snapinfiles']
     *                                 (multi-file form with 'name',
     *                                 'tmp_name', 'error' as arrays)
     * @param int         $storagegroup The group the upload goes to; 0
     *                                  means the node's own group
     *
     * @return void
     *
     * @throws \InvalidArgumentException Bad/missing filename, reserved
     *                                   filename, name of a folder there,
     *                                   upload error
     * @throws DuplicateKey              a snapin row names one of the
     *                                   files at this place
     * @throws SnapinFileProtected       a snapin in Recently Deleted needs
     *                                   one of the files, or an old file of
     *                                   one of the names is being deleted
     * @throws \RuntimeException         SSH connect / mkdir / put / rename
     *                                   failure
     */
    public static function uploadFilesToNode(
        StorageNode $StorageNode,
        array $filesArray,
        int $storagegroup = 0
    ): void {
        $names = $filesArray['name'] ?? [];
        $tmpNames = $filesArray['tmp_name'] ?? [];
        $errors = $filesArray['error'] ?? [];
        if (!is_array($names) || empty($names)) {
            throw new \InvalidArgumentException(
                _('No files provided in the "snapinfiles[]" multipart field')
            );
        }
        $transfers = [];
        foreach ($names as $idx => $name) {
            $name = basename(trim((string)$name));
            $err = (int)($errors[$idx] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException(
                    (new UploadException($err))->getMessage()
                );
            }
            if ('' === $name) {
                throw new \InvalidArgumentException(
                    _('Empty filename in upload')
                );
            }
            $sanitized = self::sanitizeSnapinFileName($name);
            $tmp = (string)($tmpNames[$idx] ?? '');
            if ('' === $tmp || !is_uploaded_file($tmp)) {
                throw new \InvalidArgumentException(
                    sprintf('%s: %s', _('Invalid upload'), $name)
                );
            }
            $transfers[] = ['src' => $tmp, 'basename' => $sanitized];
        }
        // Scorecard row 62: the rule createwithfile uses (row 22), before
        // any node call. A caller that names no group gets the node's own.
        if ($storagegroup < 1) {
            $storagegroup = (int)$StorageNode->get('storagegroupID');
        }
        $assertAllFree = static function () use ($transfers, $storagegroup, $StorageNode): void {
            foreach ($transfers as $t) {
                self::assertFileFree($t['basename'], $storagegroup, $StorageNode, 'snapinfiles');
            }
        };
        $assertAllFree();
        set_time_limit(0);
        self::$FOGSSH->username = $StorageNode->get('user');
        self::$FOGSSH->password = $StorageNode->get('pass');
        self::$FOGSSH->host = $StorageNode->get('ip');
        // The node's own ssh port, not only FOG_SSH_PORT (forum 18303).
        if (!self::$FOGSSH->connect('', $StorageNode->sshPort())) {
            throw new \RuntimeException(
                sprintf(
                    '%s: %s: %s',
                    _('Storage Node'),
                    $StorageNode->get('ip'),
                    self::$FOGSSH->failureText(_('SSH Connection has failed') . '.')
                )
            );
        }
        // Temporary path => final path of each file that is not in place yet.
        $staged = [];
        try {
            self::$FOGSSH->sftp();
            $rdir = $StorageNode->get('snapinpath');
            if (!self::$FOGSSH->exists($rdir)) {
                if (false === self::$FOGSSH->sftp_mkdir($rdir)) {
                    throw new \RuntimeException(
                        _('Failed to create snapin directory')
                        . ': ' . $rdir
                    );
                }
            }
            $dir = '/' . trim($rdir, '/') . '/';
            foreach ($transfers as $t) {
                self::assertNotFolder($dir . $t['basename']);
            }
            foreach ($transfers as $t) {
                $dest = $dir . $t['basename'];
                $tmp = $dest . '.fogupload-' . bin2hex(random_bytes(6));
                $staged[$tmp] = $dest;
                self::$FOGSSH->put($t['src'], $tmp);
            }
            // The transfers can take minutes, so ask again: a remote pick or
            // a create can take a name in that time (#3089).
            $assertAllFree();
            // For every file, before the first one moves, so a refusal
            // replaces nothing.
            self::takeBackDeletes(array_column($transfers, 'basename'), $storagegroup, $StorageNode);
            foreach ($staged as $tmp => $dest) {
                self::_replaceFile($StorageNode, $tmp, $dest);
                unset($staged[$tmp]);
            }
        } finally {
            // The error that stopped the upload is the answer; a file that
            // stays is only logged.
            foreach (array_keys($staged) as $tmp) {
                self::removeUploadTemp($StorageNode, $tmp);
            }
            self::$FOGSSH->disconnect();
        }
    }
}
