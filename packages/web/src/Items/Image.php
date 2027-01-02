<?php
/**
 * The image object
 *
 * PHP version 7.4+
 *
 * @category Image
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Exception\ImageProtected;
use FOG\Managers\HostManager;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\RemoteImageManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Util\DeployPolicy;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImageMoveJob;
use FOG\Util\ImageSource;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\SyncPathRules;
use FOG\Util\ImagingEngine;
use FOG\Util\WimEdition;

/**
 * The image object
 *
 * @category Image
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Image extends FOGController
{
    /** @return mixed */
    public function get($key = '')
    {
        $value = parent::get($key);
        if ('' === $key && is_array($value)) {
            unset($value['detectOS'], $value['detectedOS']);
        }
        return $value;
    }

    /**
     * The image formats the image pages offer: 0 (Partclone Gzip) to
     * 6 (Partclone Zstd Split 200MiB). The REST routes and the pages refuse
     * any other value (#2694).
     */
    const FORMAT_MIN = 0;
    const FORMAT_MAX = 6;
    /**
     * What a capture adds to the image path to name the replaced copy while
     * the new one lands. A copy the archive cannot take then gets a name of
     * its own: keptName() (#3494).
     */
    const ASIDE = '.movetmp';
    /**
     * The most bytes a file system takes for the name of one folder.
     */
    const FOLDER_BYTES = 255;
    /**
     * The folders of the image store that FOG itself uses: the captures in
     * progress, and the scripts of the administrator (#3695). Every check for
     * these names, and the file lists of a node, read this one list.
     */
    const RESERVED_FOLDERS = ['dev', 'postdownloadscripts', 'postinitscripts'];
    /**
     * The image table
     *
     * @var string
     */
    protected $databaseTable = 'images';
    /**
     * The Image table fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'imageID',
        'name' => 'imageName',
        'description' => 'imageDesc',
        'path' => 'imagePath',
        'createdTime' => 'imageDateTime',
        'createdBy' => 'imageCreateBy',
        'building' => 'imageBuilding',
        'size' => 'imageSize',
        'imageTypeID' => 'imageTypeID',
        'imagePartitionTypeID' => 'imagePartitionTypeID',
        'osID' => 'imageOSID',
        'deployed' => 'imageLastDeploy',
        'format' => 'imageFormat',
        'magnet' => 'imageMagnetUri',
        'protected' => 'imageProtect',
        'compress' => 'imageCompress',
        'isEnabled' => 'imageEnabled',
        'toReplicate' => 'imageReplicate',
        'srvsize' => 'imageServerSize',
        // The architecture of the machine this image was captured from, as a
        // row in `architectures` (schema step 372; it was a free-text column
        // in 370). Stamped by TaskQueue::_moveUpload() when the captured
        // bytes land, and settable by hand on the edit form for images
        // captured before any of this existed. NULL means not recorded, which
        // is why Architecture::canRun() treats unknown as allowed.
        'archID' => 'imageArchID',
        // The LOGICAL sector size, in bytes, of the disk this image was
        // captured from -- 512 or 4096, NULL when unknown. Read out of the
        // image's own sfdisk dump; see parseSectorSize(). Schema step 371.
        'sectorsize' => 'imageSectorSize',
        // How many times this image has been captured (schema step 519,
        // #2429). TaskQueue::_moveUpload() adds 1 when a capture lands. 0
        // means captured before this existed. A manifest and a verification
        // are tied to a generation, so a recapture makes them stale.
        'generation' => 'imageGeneration',
        // The Allow remote pull box (ADR 0055, D2): off by default. Last, so
        // no grid column position moves.
        'allowRemotePull' => 'imageAllowRemotePull',
        // How many older generations of this image the archive keeps (schema
        // step 565, #2331). NULL inherits IMAGEARCHIVEGENERATIONS, 0 turns
        // history off for this image, 1 to 100 keeps that many. Last, so no
        // grid column position moves.
        'archiveKeep' => 'imageArchiveKeep',
        'engine' => 'imageEngine',
        // The DISM /Compress level of a WIM capture (#3384): one of
        // ImagingEngine::WIM_COMPRESS_LEVELS. A Partclone image ignores it.
        'wimCompress' => 'imageWimCompress',
        // Whether FOS removes dead UEFI boot entries after a deploy (#3567).
        // One of ImagingEngine::CLEAN_BOOT_ENTRIES, and a WIM image ignores it.
        // A new field goes after it, so no grid column position moves.
        'cleanBootEntries' => 'imageCleanBootEntries',
        // #3574: the index and the applied size of an imported WIM file.
        // wimAppliedBytes 0 means a FOG capture. WimImport writes both, so
        // Route::$serverOwnedFields refuses them from a client.
        'wimIndex' => 'imageWimIndex',
        'wimAppliedBytes' => 'imageWimAppliedBytes',
        // Whether a WIM deploy makes a recovery partition with WinRE
        // (#3578): 0 or 1. A Partclone image ignores it.
        'wimRecovery' => 'imageWimRecovery',
        // #3571: the image that holds the WIM file of an edition, NULL for an
        // image with its own files. Only WimEdition writes it.
        'wimSourceID' => 'imageWimSourceID',
        // #3690: whether the image waits for data. ImagingEngine::DATA_READY
        // or DATA_AWAITING; any other value is refused everywhere, also
        // DATA_CHANGING (#3643). Only ImageEngineChange and ImageEngineJob
        // set this field, and a capture, a WIM import or a remote pull clears
        // it.
        'dataState' => 'imageDataState',
        // Whether a deploy turns Fast Startup off in the deployed Windows: 0
        // or 1. For both engines (#3790, #4014). The name keeps "wim" because
        // the API has it. Last, so no grid column position moves.
        'wimFastStartupOff' => 'imageWimFastStartupOff',
        'detectOS' => 'imageDetectOS',
        'detectedOS' => 'imageDetectedOS'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'path',
        'imageTypeID'
    ];
    protected $databaseFieldsRequiredWhen = [
        'osID' => ['detectOS' => ['not' => [1, '1', true]]]
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'hosts',
        'storagegroups',
        'os',
        'imagepartitiontype',
        'imagetype',
        'arch'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'OS' => [
            'id',
            'osID',
            'os'
        ],
        'ImagePartitionType' => [
            'id',
            'imagePartitionTypeID',
            'imagepartitiontype'
        ],
        'ImageType' => [
            'id',
            'imageTypeID',
            'imagetype'
        ],
        'Architecture' => [
            'id',
            'archID',
            'arch'
        ]
    ];
    /**
     * The logical sector size recorded in an sfdisk dump.
     *
     * FOS writes the source disk's geometry into the dump at capture, and
     * util-linux 2.35+ puts the logical sector size on its own line:
     *
     *     label: gpt
     *     device: /dev/sda
     *     unit: sectors
     *     sector-size: 4096
     *
     * This is the same line, read the same way, that
     * validateImageSectorSize() in FOS's funcs.sh keys its refusal off. Two
     * readers of one fact is one too many, but the alternative is asking FOS
     * to report something it has been writing to disk for years -- which
     * would need an init release to reach anybody.
     *
     * Returns 0 when the dump has no such line. That is not a failure: dumps
     * written before util-linux 2.35 do not carry it, and FOS treats the same
     * absence as "allow the deploy rather than guess". Nothing here may be
     * stricter than the code doing the actual refusing.
     *
     * @param string $dump the contents of a d<N>.*partitions file
     *
     * @return int bytes, or 0 when the dump does not say
     */
    public static function parseSectorSize($dump)
    {
        if (!preg_match('/^sector-size:\\s*(\\d+)\\s*$/mi', (string)$dump, $m)) {
            return 0;
        }

        return (int)$m[1];
    }
    /**
     * How a sector size should be described to a person.
     *
     * 4096 is 4Kn. 512 is deliberately NOT called "512n" or "512e": those
     * differ only in PHYSICAL block size, which no capture records, and they
     * are interchangeable as deploy targets anyway because only the logical
     * size governs whether an image's geometry fits. Claiming one or the
     * other would be inventing a fact.
     *
     * @param int $bytes the logical sector size
     *
     * @return string '' when unknown
     */
    public static function sectorSizeLabel($bytes)
    {
        $bytes = (int)$bytes;
        if ($bytes < 1) {
            return '';
        }
        if (4096 === $bytes) {
            return '4Kn (4096-byte logical sectors)';
        }
        if (512 === $bytes) {
            return '512n/512e (512-byte logical sectors)';
        }

        return sprintf('%d-byte logical sectors', $bytes);
    }
    /**
     * Removes the item from the database
     *
     * @param string $key the key to remove
     *
     * @throws \Exception
     * @return bool
     */
    public function destroy($key = 'id')
    {
        // Checks the raw id before the cascade clears hostImage (#3299), as
        // Group::destroy() does. deletemass() checks again over the ids it
        // locks.
        self::assertDeleteInScope([$this->get('id')]);
        // FOGController::destroy() deletes through Route::deletemass(), which
        // removes the image, its cascade and fires DELETEMASS_API (#3158).
        return parent::destroy($key);
    }
    /**
     * Whether giving this image to these hosts changes one of them.
     *
     * For an edit of several hosts, which is checked against the scope of the
     * image only when the image is new to a host. No hosts counts as new.
     *
     * @param int   $imageID the image id
     * @param array $hostIDs the ids of the hosts that get it
     *
     * @return bool
     */
    public static function isNewFor($imageID, array $hostIDs)
    {
        $hostIDs = array_values(array_unique(self::positiveIntIds($hostIDs)));
        return count($hostIDs) < 1
            || Route::getCount(
                'host',
                ['id' => $hostIDs, 'imageID' => [(int)$imageID]]
            ) < count($hostIDs);
    }
    /**
     * Refuses an image delete when a host outside the scope uses the image.
     *
     * Deleting an image clears hostImage on every host that uses it, and
     * cancels its active tasks and boot PINs. Images carry no site, so a
     * bounded caller must not delete an image that a host outside their
     * sites uses, or that an active task on such a host uses (#3299). The
     * refusal names only the count of distinct hosts, as #2713 does. One
     * query reads the hosts of all the ids; the scope is compared in PHP,
     * as Group::assertDeleteInScope() does.
     *
     * @param array $ids the image ids about to be deleted
     *
     * @throws \Exception code 409 when a host outside the scope uses an image
     *                    or has an active task on one
     *
     * @return void
     */
    public static function assertDeleteInScope($ids)
    {
        $ids = self::positiveIntIds($ids);
        if (count($ids) < 1) {
            return;
        }
        $scope = Authorization::scopedObjectIDs('host');
        if (null === $scope) {
            return;
        }
        // The cascade also cancels the active tasks on the image, so a host
        // with one counts even when its hostImage differs. The states are
        // the ones RouteEntityDelete::_preDeleteEffectsFor() cancels: queued
        // and in progress.
        $states = array_values(
            array_unique(
                array_map(
                    'intval',
                    self::fastmerge(
                        (array)self::getQueuedStates(),
                        (array)self::getProgressState()
                    )
                )
            )
        );
        $idMarks = implode(',', array_fill(0, count($ids), '?'));
        $rows = self::$DB->link()->prepare(
            'SELECT `hostID` FROM `hosts` WHERE `hostImage` IN ('
            . $idMarks . ') UNION SELECT `h`.`hostID` FROM `tasks` `t` '
            . 'INNER JOIN `hosts` `h` ON `h`.`hostID` = `t`.`taskHostID` '
            . 'WHERE (`t`.`taskImageID` IN (' . $idMarks . ') '
            // The task of an edition names the image that holds the file.
            . 'OR `t`.`taskWimEditionID` IN (' . $idMarks . ')) '
            . 'AND `t`.`taskStateID` IN ('
            . implode(',', array_fill(0, count($states), '?')) . ')'
        );
        $rows->execute(array_merge($ids, $ids, $ids, $states));
        $hosts = array_unique(
            array_map('intval', $rows->fetchAll(\PDO::FETCH_COLUMN))
        );
        $rows->closeCursor();
        $outside = count(
            array_diff($hosts, array_map('intval', (array)$scope))
        );
        if ($outside < 1) {
            return;
        }
        // A mass delete of several images names them in the plural.
        $message = count(array_unique($ids)) > 1
            ? ngettext(
                '%d host outside your sites uses these images.',
                '%d hosts outside your sites use these images.',
                $outside
            )
            : ngettext(
                '%d host outside your sites uses this image.',
                '%d hosts outside your sites use this image.',
                $outside
            );
        throw new \Exception(
            sprintf($message, $outside),
            \FOG\Router\HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * Why nothing may write to this image or copy it now, '' when it may
     * (#3643).
     *
     * One plain statement, so a caller sees the stored state and not that of
     * an object it loaded before. An image that is not there refuses nothing:
     * the caller has its own answer for that.
     *
     * @param int    $imageID the image
     * @param string $lock    '', ' FOR UPDATE' or ' LOCK IN SHARE MODE'. A
     *                        lock needs a transaction of the caller.
     *
     * @throws \InvalidArgumentException for another lock
     * @throws \PDOException             when the read fails, so the caller
     *                                   refuses
     *
     * @return string
     */
    public static function changingRefusal(int $imageID, string $lock = ''): string
    {
        if (!in_array($lock, ['', ' FOR UPDATE', ' LOCK IN SHARE MODE'], true)) {
            throw new \InvalidArgumentException('Unknown row lock');
        }
        $query = self::$DB->link()->prepare(
            'SELECT `imageDataState` FROM `images` WHERE `imageID` = ?' . $lock
        );
        $query->execute([$imageID]);
        $state = $query->fetchColumn();
        $query->closeCursor();
        return false === $state ? '' : ImagingEngine::stateRefusal($state);
    }
    /**
     * Refuses to delete an image while FOG changes its engine (#3643).
     *
     * Recently Deleted would keep the state, and a restored copy would have
     * it with nothing that works on it. The text names no image.
     *
     * @param array $ids the image ids about to be deleted
     *
     * @throws \Exception code 409
     *
     * @return void
     */
    public static function assertNoneChanging(array $ids): void
    {
        $ids = self::positiveIntIds($ids);
        if (count($ids) < 1) {
            return;
        }
        $query = self::$DB->link()->prepare(
            'SELECT 1 FROM `images` WHERE `imageDataState` NOT IN ('
            . ImagingEngine::DATA_READY . ', ' . ImagingEngine::DATA_AWAITING . ') AND `imageID` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') LIMIT 1'
        );
        $query->execute($ids);
        $changing = $query->fetchColumn();
        $query->closeCursor();
        if (false !== $changing) {
            throw new \Exception(
                _('The imaging engine of an image is being changed. Wait until it is done, or cancel the change, then delete the image.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Refuses to delete an image while FOG moves its files to another storage
     * pool (#3128).
     *
     * The queued delete would read a place that is not certain. The text names
     * no image and no storage node.
     *
     * @param array $ids the image ids about to be deleted
     *
     * @throws \Exception code 409
     *
     * @return void
     */
    public static function assertNoneMoving(array $ids): void
    {
        if (self::_isMoving($ids)) {
            throw new \Exception(
                _('FOG moves the files of an image to another storage pool. Wait until the move is done, then delete the image.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Does FOG move the files of one of these images, on any storage node?
     *
     * @param array $ids the image ids
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return bool
     */
    private static function _isMoving(array $ids): bool
    {
        $ids = self::positiveIntIds($ids);
        if (count($ids) < 1) {
            return false;
        }
        $query = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageOnNode` WHERE `ionMoving` = 1 AND `ionImageID` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') LIMIT 1'
        );
        $query->execute($ids);
        $moving = $query->fetchColumn();
        $query->closeCursor();
        // The old files are still there after the switch, with the fence down.
        return false !== $moving || ImageMoveJob::isMoving($ids);
    }
    /**
     * The fields that a save gives a new or a changed value.
     *
     * An image that came with its task (Task::getImage()) has no original
     * values: setQuery() does not set them (#3494). Then the stored row is
     * read, so an old value is not taken for a changed one.
     *
     * @param string[] $fields the fields to compare
     *
     * @return string[] all of them for an image with no stored row
     */
    private function _changedFields(array $fields): array
    {
        $stored = $this->original;
        if ((int)$this->get('id') < 1) {
            $stored = [];
        } elseif (array_diff_key(array_flip($fields), $stored)) {
            $query = self::$DB->link()->prepare('SELECT * FROM `images` WHERE `imageID` = ?');
            $query->execute([(int)$this->get('id')]);
            $row = $query->fetchAll(\PDO::FETCH_ASSOC)[0] ?? [];
            foreach ($fields as $field) {
                $column = $this->databaseFields[$field];
                if (!array_key_exists($field, $stored) && array_key_exists($column, $row)) {
                    $stored[$field] = $row[$column];
                }
            }
        }
        return array_values(array_filter($fields, function ($field) use ($stored) {
            return !array_key_exists($field, $stored)
                || (string)$stored[$field] !== (string)$this->get($field);
        }));
    }
    /**
     * True when another image has the folder that a path names (#3629).
     *
     * It compares the folders, not the text: `win`, `win/` and `/win` are one
     * folder. So every writer of a path has the same answer.
     *
     * @param string $path     the path
     * @param int    $exceptID an image that may have the folder
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return bool
     */
    public static function pathInUse(string $path, int $exceptID = 0): bool
    {
        $mine = StorageNode::plainPath($path);
        $query = self::$DB->link()->prepare('SELECT `imagePath` FROM `images` WHERE `imageID` <> ?');
        $query->execute([$exceptID]);
        foreach ($query->fetchAll(\PDO::FETCH_COLUMN) as $other) {
            if ($mine === StorageNode::plainPath((string)$other)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Is a task of this image queued or in progress?
     *
     * Not through Route: a site scope would hide the task of a host that the
     * user cannot see.
     *
     * @param bool $hold Reads the tasks as they are now, not as an open
     *                   transaction saw them first, and lets no new task of
     *                   this image in until that transaction ends (#3619).
     *                   Lock the row of the image first: a new task locks it
     *                   too, through its foreign key.
     *
     * @throws \PDOException When the tasks cannot be read.
     *
     * @return bool
     */
    public function hasActiveTask(bool $hold = false): bool
    {
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        $index = '';
        if ($hold) {
            // By the index of the image alone: a scan of the table would wait
            // for a new task that waits for the row of the image, a deadlock.
            // With no foreign key there can be no index, and no such wait.
            $keys = self::$DB->link()->query(
                'SELECT `INDEX_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE()'
                . " AND `TABLE_NAME` = 'tasks' AND `COLUMN_NAME` = 'taskImageID' AND `SEQ_IN_INDEX` = 1 LIMIT 1"
            );
            $name = (string)$keys->fetchColumn();
            $keys->closeCursor();
            $index = '' === $name ? '' : ' FORCE INDEX (`' . str_replace('`', '``', $name) . '`)';
        }
        $tasks = self::$DB->link()->prepare(
            'SELECT 1 FROM `tasks`' . $index . ' WHERE `taskImageID` = ? AND `taskStateID` IN ('
            . implode(',', array_fill(0, count($states), '?')) . ') LIMIT 1' . ($hold ? ' LOCK IN SHARE MODE' : '')
        );
        $tasks->execute(array_merge([(int)$this->get('id')], $states));
        $active = $tasks->fetchColumn();
        $tasks->closeCursor();
        return false !== $active;
    }
    /**
     * Raises the generation of a WIM image that gets another path (#3574).
     *
     * A verified copy belongs to the files of the old folder. With the
     * generation unchanged, it lets the image deploy from the new folder
     * before those files are checked, and the disk is erased before the
     * WinPE script finds a bad one. The next full verify pass makes the
     * image deployable again. An image that has no generation to verify
     * keeps its 0.
     *
     * An imported index belongs to the old file too, so it goes: the image
     * needs a new import.
     *
     * The stored row decides, locked until the save is done. An import can
     * commit after this image was loaded, and its index must not stay with
     * the new path. Call it in the transaction of the save.
     *
     * A task that runs now reads the old folder, and gets a 404 from the new
     * generation after its disk is erased. So an active task refuses the path.
     *
     * @throws \Exception code 409 when a task of this image is active
     *
     * @return void
     */
    private function _leaveWimFolder(): void
    {
        $query = self::$DB->link()->prepare(
            'SELECT `imageGeneration` AS `generation`, `imageWimIndex` AS `wimIndex`,'
            . ' `imageWimAppliedBytes` AS `wimAppliedBytes`, `imagePath` AS `path` FROM `images` WHERE `imageID` = ? FOR UPDATE'
        );
        $query->execute([(int)$this->get('id')]);
        $stored = $query->fetch(\PDO::FETCH_ASSOC);
        $query->closeCursor();
        // A slash at an end names no other folder (ImageVerify::imageFolder()).
        if (!$stored || trim((string)$stored['path'], '/') === trim((string)$this->get('path'), '/')) {
            return;
        }
        unset($stored['path']);
        if ($this->hasActiveTask(true)) {
            throw new \Exception(
                _('This image has an active task. Wait for it or cancel it, then change the path again.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        // save() writes only what differs from the row as it was loaded, and
        // from what an edit page showed. No user edits these three, so what
        // the page showed says nothing about them.
        $this->original = array_merge($this->original, $stored);
        $this->editBaseline = array_diff_key($this->editBaseline, $stored);
        $generation = max((int)$stored['generation'], (int)$this->get('generation'));
        $imported = (int)$stored['wimAppliedBytes'] > 0;
        // A restored image has a manifest at generation 0.
        if (!$imported
            && $generation < 1
            && !(new ImageManifestFileManager())->hasGeneration((int)$this->get('id'), $generation)
        ) {
            return;
        }
        $this->set('wimIndex', 1)
            ->set('wimAppliedBytes', 0)
            ->set('generation', $generation + 1);
    }
    /**
     * Finds an image whose path is a folder, inside it or around it, on any
     * storage group (#4176).
     *
     * FOGFileDeleter asks this before it deletes an image folder on a node.
     * Two nodes with different addresses can use one share, and nothing in the
     * database says so. So it compares only the paths, as _assertPathFree()
     * does. A path with no folder name does not count. A kept copy with no
     * image ID goes by the path, as in folderUsedAt(). That method answers for
     * one machine, and a capture keeps its rules.
     *
     * @param string $folder        the folder, relative to the image store
     * @param int    $exceptImageID an image that does not count, 0 for none
     * @param callable|null $counts gets the ID and the plain path of an image
     *                              that overlaps, and says whether it counts.
     *                              Null when each one counts
     *
     * @throws \PDOException when the read fails, so the caller keeps the folder
     *
     * @return array|null ['id' => int, 'name' => string, 'path' => string, as
     *                    stored] of the lowest image ID, or null
     */
    public static function pathOverlap(string $folder, int $exceptImageID = 0, ?callable $counts = null): ?array
    {
        $mine = StorageNode::plainPath($folder);
        $rows = self::$DB->link()->query('SELECT `imageID`, `imageName`, `imagePath` FROM `images` ORDER BY `imageID`');
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $path)) {
            if ((int)$id !== $exceptImageID && self::isOverlap($mine, StorageNode::plainPath((string)$path))
                && (null === $counts || $counts((int)$id, StorageNode::plainPath((string)$path)))
            ) {
                return ['id' => (int)$id, 'name' => (string)$name, 'path' => (string)$path];
            }
        }
        return null;
    }
    /**
     * Can an image use a folder, by the two paths alone (#4176)? True for the
     * same folder, one inside the other, and a kept copy with no image ID of
     * the image. An image path with no folder name is no folder.
     *
     * @param string $folder the folder, as StorageNode::plainPath() gives it
     * @param string $image  the path of the image, in the same form
     *
     * @return bool
     */
    public static function isOverlap(string $folder, string $image): bool
    {
        if ('' === $image) {
            return false;
        }
        $copy = self::keptName($folder, $image);
        return 0 === strpos($folder . '/', $image . '/')
            || 0 === strpos($image . '/', $folder . '/')
            || ($copy && $copy['image'] < 1);
    }
    /**
     * Refuses the folder of another image, and a path inside it (#3531) or
     * around it.
     *
     * A capture or a delete of the outer image takes its whole folder, so the
     * files of the inner one would go with it. Every image counts, whatever
     * its storage groups are: a group can be added later, and that checks no
     * path.
     *
     * A path with no folder name is the image store, so it is around every
     * image, also when there is no other one yet (#3549).
     *
     * @param string $path the new path
     *
     * @throws \InvalidArgumentException code 400
     *
     * @return void
     */
    private function _assertPathFree(string $path)
    {
        if (SyncPathRules::isPoolAliasPath($path)) {
            throw new \InvalidArgumentException(_('The image path uses the reserved NFS pool alias folder.'), 400);
        }
        $mine = StorageNode::plainPath($path);
        if ('' === $mine) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The image path "%s" names no folder, so it is the whole image store. A capture or a delete of this image would remove the files of every image. Use a folder name.'),
                    $path
                ),
                400
            );
        }
        if (self::pathInUse($path, (int)$this->get('id'))) {
            throw new \InvalidArgumentException(
                _('The path requested is already in use by another image!'),
                400
            );
        }
        $query = self::$DB->link()->prepare(
            'SELECT `imageID`, `imageName`, `imagePath` FROM `images` WHERE `imageID` <> ? ORDER BY `imageID`'
        );
        $query->execute([(int)$this->get('id')]);
        foreach ($query->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $other)) {
            $theirs = StorageNode::plainPath((string)$other);
            if ('' === $theirs) {
                continue;
            }
            if (0 === strpos($mine, $theirs . '/')) {
                $text = _('The image path %1$s is inside %2$s, the folder of image %3$s. A capture or a delete of that image would remove the files of this one. Use a path outside that folder.');
                $unnamed = _('The image path %s is inside the folder of another image. A capture or a delete of that image would remove the files of this one. Use a path outside that folder.');
            } elseif (0 === strpos($theirs, $mine . '/')) {
                $text = _('The image path %1$s contains %2$s, the folder of image %3$s. A capture or a delete of this image would remove the files of that one. Use another path.');
                $unnamed = _('The image path %s contains the folder of another image. A capture or a delete of this image would remove the files of that one. Use another path.');
            } else {
                continue;
            }
            $text = sprintf($text, $path, $other, $name);
            // The name and the folder of an image the user may not see go to
            // the log only, so an administrator can still find it.
            if (!self::_mayName((int)$id, false)) {
                self::logFault($text);
                $text = sprintf($unnamed, $path);
            }
            throw new \InvalidArgumentException($text, 400);
        }
    }
    /**
     * Stores data into the database
     *
     * @return bool|object
     */
    public function save()
    {
        if ($this->detectsOS()) {
            if (ImagingEngine::WIM === $this->get('engine')) {
                throw new \InvalidArgumentException(_('A WIM image requires an explicit operating system.'), 400);
            }
            if (!(int)$this->get('osID') && !(int)$this->get('id')) {
                $this->set('dataState', ImagingEngine::DATA_AWAITING);
                $this->set('osID', null);
            }
        }
        if (array_key_exists('engine', $this->dirty)) {
            $engine = $this->data['engine'];
            ImagingEngine::assertValue($engine);
            if ((int)$this->get('id') > 0
                && $engine !== ($this->original['engine'] ?? ImagingEngine::PARTCLONE)
            ) {
                throw new \InvalidArgumentException(
                    _('A save cannot change the imaging engine of an image.'),
                    400
                );
            }
        }
        // Before the checks of the values: an edition can have no other value
        // (#3571).
        if ((int)$this->get('id') > 0
            && WimEdition::isEdition($this)
            && $this->_changedFields(WimEdition::FIXED)
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('Image %s uses the WIM file of another image. Only its name, description, Enabled and Protected can change.'),
                    (string)$this->get('name')
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        // A pull writes files to the folder of its image, and an edition has
        // none. RemoteImage::save() refuses the other order.
        if ((int)$this->get('id') > 0
            && WimEdition::isEdition($this)
            && $this->_changedFields(['wimSourceID'])
            && null !== (new RemoteImageManager())->linkOf((int)$this->get('id'))
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('Image %s is pulled from another FOG server, so it cannot use the WIM file of another image.'),
                    (string)$this->get('name')
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($this->isDirty('storagegroups') && self::positiveIntIds($this->get('storagegroups'))) {
            WimEdition::assertNoStorageGroup([$this->get('id')]);
        }
        if (array_key_exists('wimCompress', $this->dirty)) {
            ImagingEngine::assertWimCompress($this->data['wimCompress']);
        }
        if (array_key_exists('cleanBootEntries', $this->dirty)) {
            ImagingEngine::assertCleanBootEntries($this->data['cleanBootEntries']);
        }
        if (array_key_exists('wimRecovery', $this->dirty)) {
            ImagingEngine::assertWimRecovery($this->data['wimRecovery']);
            $this->set('wimRecovery', (int)$this->data['wimRecovery']);
        }
        if (array_key_exists('wimFastStartupOff', $this->dirty)) {
            ImagingEngine::assertWimFastStartupOff($this->data['wimFastStartupOff']);
            $this->set('wimFastStartupOff', (int)$this->data['wimFastStartupOff']);
        }
        $changed = $this->_changedFields(['name', 'path', 'archiveKeep']);
        // The name goes into the transfer log name that the lftp script
        // holds, and lftp splits that script at a newline. So a new or a
        // changed name may not have a control character.
        $imageName = (string)$this->get('name');
        if (in_array('name', $changed, true)) {
            if (SyncPathRules::hasControlChar($imageName)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image name %s has a control character.'),
                        addcslashes($imageName, "\0..\37\177")
                    ),
                    400
                );
            }
        }
        // An image path may not overlap a sync item (#2336). The replicator
        // deletes what is not in the image on a target, and an image delete
        // "and file" removes the folder, so either one would remove the
        // files of the sync item. Checked only for a new or a changed path,
        // so an unrelated save of an image never reads the sync items.
        $path = (string)$this->get('path');
        if (in_array('path', $changed, true)) {
            // FOG deletes the files of the stored path in this state, so the
            // path must not move (#3643). An old edit page that did not touch
            // the path posts the one it showed, and that is not written.
            if ((int)$this->get('id') > 0
                && !$this->editUntouched('path')
                && '' !== self::changingRefusal((int)$this->get('id'))
            ) {
                throw new \InvalidArgumentException(
                    _('The imaging engine of this image is being changed. Change the path when that is done.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            // A move copies the files of the stored path (#3128).
            if (!$this->editUntouched('path') && self::_isMoving([$this->get('id')])) {
                throw new \InvalidArgumentException(
                    _('FOG moves the files of this image to another storage pool. Change the path when the move is done.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            // The path reaches the lftp script too: no control character.
            if (SyncPathRules::hasControlChar($path)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image path %s has a control character.'),
                        addcslashes($path, "\0..\37\177")
                    ),
                    400
                );
            }
            // A `.` or `..` folder makes the path mean another folder on
            // the node, or one outside ftppath: the same escape as #2336.
            // Checked first, so its own message shows, not an overlap.
            if (SyncPathRules::hasDotFolder($path)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image path %s has a . or .. folder. Use a path without them.'),
                        $path
                    ),
                    400
                );
            }
            self::assertNotReserved($path);
            // The longest name of such a copy must fit in the same folder.
            $room = self::FOLDER_BYTES
                - strlen(self::ASIDE . '.img2147483647.gen4294967295.999' . ImageArchiveStore::DROP);
            if (strlen(substr((string)strrchr('/' . trim($path, '/'), '/'), 1)) > $room) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The last folder name of the image path %1$s is too long. Use %2$d bytes or fewer, so FOG can give a name to the replaced copies of the image.'),
                        $path,
                        $room
                    ),
                    400
                );
            }
            $why = SyncPathRules::overlapReason(
                $path,
                SyncPath::itemEntries(SyncPath::others())
            );
            if (null !== $why) {
                throw new \InvalidArgumentException($why, 400);
            }
            $this->_assertPathFree($path);
        }
        // The keep number is NULL (inherit), or a whole number 0 to 100. The
        // REST PUT and PATCH and the edit page save through here, so they
        // share this one check. Checked only for a new image or a changed
        // number, as the name and the path are, so an unrelated save never
        // trips on the stored value.
        $keep = $this->get('archiveKeep');
        if (in_array('archiveKeep', $changed, true)
            && null !== $keep && '' !== trim((string)$keep)
            && (false === filter_var(
                trim((string)$keep),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 100]]
            ))
        ) {
            throw new \InvalidArgumentException(
                _('Generations to keep must be empty or a whole number from 0 to 100.'),
                400
            );
        }
        // A pulled image stays disabled while its files move and until its
        // first pull finishes (ADR 0055, decision 7). The puller writes the
        // flag itself; the UI and the API come through here.
        if ((int)$this->get('id') > 0 && 1 === (int)$this->get('isEnabled')) {
            if ((new RemoteImageManager())->enableLocked((int)$this->get('id'))) {
                throw new \InvalidArgumentException(
                    _('This image stays disabled until its first pull finishes, and while its files move.'),
                    400
                );
            }
        }
        if ((int)$this->get('id') > 0
            && ImagingEngine::WIM === $this->get('engine')
            && in_array('path', $changed, true)
            // An old edit page posts the path that it showed. It is not
            // written, so the image keeps its folder.
            && !$this->editUntouched('path')
        ) {
            try {
                $saved = self::$DB->transaction(function () {
                    $this->_leaveWimFolder();
                    return parent::save();
                });
            } catch (\PDOException $e) {
                // As parent::save() answers one. A caller with a transaction
                // of its own must roll it back.
                if (self::$DB->hasActiveTransaction()) {
                    throw $e;
                }
                self::logFault('Image path change: ' . $e->getMessage());
                $saved = false;
            }
        } else {
            $saved = parent::save();
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!$saved) {
            return false;
        }
        if (in_array('path', $changed, true)) {
            // The text of a refusal names the folder of the image, and nobody
            // has asked about the new one yet (#4338).
            try {
                self::$DB->link()->prepare(
                    'DELETE FROM `imageCopyWaits` WHERE `icwImageID` = ? AND ' . ImageCopyWaitManager::refusalSql()
                )->execute([(int)$this->get('id')]);
            } catch (\PDOException $e) {
                // The image is saved. The next pass writes the reason again.
                self::logFault('Image path change: ' . $e->getMessage());
            }
        }
        // isDirty(), not isPopulated(): isPopulated() is also true when
        // 'hosts' was merely lazy-loaded for reading, which would make an
        // unrelated image save (e.g. renaming it) re-run this whole
        // reassignment block for a no-op result. isDirty() only reports
        // true when the caller actually set the host list.
        if ($this->isDirty('hosts')) {
            $ids = Route::getIds(
                'host',
                ['imageID' => $this->get('id')]
            );
            // What THIS object changed: the hosts it dropped from the list
            // it first read (and that are still on the image), and the hosts
            // it added. A host another writer put on the image after that
            // read is in $ids and not in the list, and is not removed. With
            // no first read of the list (a new image) the table is the
            // baseline, as it always was.
            $hosts = self::positiveIntIds($this->get('hosts'));
            $base = array_key_exists('hosts', $this->assocBaseline)
                ? self::positiveIntIds($this->assocBaseline['hosts'])
                : null;
            $AddIDs = $hosts;
            if (null !== $base) {
                $RemIDs = array_intersect(
                    array_diff($base, $hosts),
                    (array)$ids
                );
                $AddIDs = array_diff($hosts, $base);
            } elseif (count($this->get('hosts')) > 0) {
                $DBIDs = $ids;
            } else {
                $RemIDs = $ids;
            }
            if (!isset($RemIDs)) {
                $DBCount = count($DBIDs);
                $tokeep = count($this->get('hosts'));
                if ($DBCount > 0
                    && $DBCount != $tokeep
                ) {
                    $RemIDs = array_diff(
                        (array)$DBIDs,
                        (array)$this->get('hosts')
                    );
                }
            }
            $this->assocBaseline['hosts'] = $hosts;
            $RemIDs = array_filter($RemIDs ?? []);
            if (count($RemIDs) > 0) {
                (new HostManager())->update(
                    [
                        'imageID' => $this->get('id'),
                        'id' => $RemIDs
                    ],
                    '',
                    // NULL, not 0 -- see schema step 386. A host with no
                    // image is a host whose hostImage is NULL.
                    ['imageID' => null]
                );
                unset($RemIDs);
            }
            // No early return for an emptied list (#2689): the storage
            // groups, the primary group and the closing load() below must
            // still run. With no hosts, $AddIDs is empty.
            if (count($AddIDs) > 0) {
                (new HostManager())
                    ->update(
                        ['id' => array_values($AddIDs)],
                        '',
                        ['imageID' => $this->get('id')]
                    );
            }
        }
        $find = [
            'imageID' => $this->get('id'),
            'primary' => 1
        ];
        $primary = Route::getIds(
            'imageassociation',
            $find,
            'storagegroupID'
        );
        $this->assocSetter('Image', 'storagegroup');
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

    /** A capture-time OS choice may be unresolved until the first generation lands. */
    public function isValid()
    {
        return parent::isValid() && ($this->detectsOS() || false !== filter_var(
            $this->get('osID'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        ));
    }

    /**
     * Whether a new capture must resolve the operating system from its source.
     */
    public function detectsOS(): bool
    {
        return 1 === (int)$this->get('detectOS');
    }
    /**
     * Refuses a capture of a protected image: it would replace the files.
     * Refuses one of an image whose folder holds the folder of another image
     * too: that folder moves as a whole when the capture lands (#3531).
     * Refuses one into the files of an image in Recently Deleted (#3781).
     * Refuses one of an edition: its file is that of another image (#3571).
     * Refuses one that another image store needs: assertNoOtherStore().
     * Refuses one that no enabled master node can take (#4429).
     *
     * Host::createImagePackage() and Group::createImagePackage() call it,
     * so every way to start a capture has the check. Route calls it when an
     * edit turns a task into one.
     *
     * @throws ImageProtected code 400
     * @throws \Exception     when a read fails, so nothing starts
     *
     * @return void
     */
    public function assertCapturable()
    {
        if (WimEdition::isEdition($this)) {
            throw new ImageProtected(
                WimEdition::filesRefusal($this),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($this->get('protected')) {
            throw new ImageProtected(
                _('Image is protected'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $path = (string)$this->get('path');
        // No such image: the other checks of the caller answer that.
        if ('' === $path) {
            return;
        }
        $inside = self::foldersInside($path, (int)$this->get('id'));
        // Only the places where a capture of this image can land: the site of
        // the host picks one of them (BootMenuBase::captureSiteMaster()). A
        // plugin can still send it to another group, so TaskQueue::checkout()
        // asks again.
        $places = $this->_capturePlaces((array)$this->get('storagegroups') ?: [$this->getStorageGroup()->get('id')]);
        // No group of the image can take the upload. The check-in would refuse
        // it, so say it now (#4429). A plugin can choose another group.
        if (!$places && !self::$HookManager->hasListeners('HOST_NEW_SETTINGS')) {
            throw new ImageProtected(ImageSource::noMasterText(), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        foreach ($places as list($group, $ip, $root, $nodeID, $node)) {
            $this->assertNoOtherStore(
                (object)['id' => $nodeID, 'name' => $node, 'ip' => $ip, 'storagegroupID' => $group, 'ftppath' => $root]
            );
            $here = $inside ? StorageNode::itemsAt('image', $group, $ip, $root) : [];
            foreach ($here as $row) {
                if (isset($inside[$row['id']])) {
                    $text = sprintf(
                        _('The folder of image %1$s contains the folder of image %2$s, so a capture of %1$s would remove the files of %2$s. Change the image path of %1$s to a folder of its own.'),
                        $this->get('name'),
                        $row['name']
                    );
                    if (!self::_mayName((int)$row['id'], false)) {
                        self::logFault($text);
                        $text = sprintf(
                            _('The folder of image %1$s contains the folder of another image, so a capture of %1$s would remove the files of that image. Change the image path of %1$s to a folder of its own.'),
                            $this->get('name')
                        );
                    }
                    // The user may not see this image itself (#4673).
                    $text = DeployPolicy::scopedText(
                        $text,
                        _('The folder of the image contains the folder of another image, so a capture would remove the files of that image. Change the image path to a folder of its own.'),
                        ['image' => (int)$this->get('id')]
                    );
                    throw new ImageProtected($text, HTTPResponseCodes::HTTP_BAD_REQUEST);
                }
            }
        }
        $why = self::deletedImageRefusal($path, $places, $path, (int)$this->get('id'));
        if (null !== $why) {
            throw new ImageProtected($why, HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
    }
    /**
     * masterPlaces() for a capture of this image, each with the store that it
     * uses there: a storage pool can have another root than the node (#3128).
     * A pool that is off counts too. It stops no capture to another node:
     * StoragePaths::admitCapture() refuses the node that gets this one.
     *
     * @param int[] $groups the storage group IDs
     *
     * @throws \PDOException when a read fails, so the caller refuses
     *
     * @return array as masterPlaces()
     */
    private function _capturePlaces(array $groups): array
    {
        $places = self::masterPlaces($groups);
        foreach ($places as $at => list(, , $root, $nodeID)) {
            $places[$at][2] = StoragePaths::configuredFtpRoot((int)$this->get('id'), $nodeID) ?: $root;
        }
        return $places;
    }
    /**
     * The places where FOG writes the files of an image in these storage
     * groups: the enabled master nodes.
     *
     * @param int[] $groups the storage group IDs
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return array each [int group ID, string address, string image path,
     *               int node ID, string node name]
     */
    public static function masterPlaces(array $groups): array
    {
        $masters = self::$DB->link()->prepare(
            'SELECT `ngmGroupID`, `ngmHostname`, `ngmFTPPath`, `ngmID`, `ngmMemberName` FROM `nfsGroupMembers`'
            . " WHERE `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1' AND FIND_IN_SET(`ngmGroupID`, ?)"
        );
        $masters->execute([implode(',', $groups)]);
        return array_map(static function (array $row): array {
            return [(int)$row[0], (string)$row[1], (string)$row[2], (int)$row[3], (string)$row[4]];
        }, $masters->fetchAll(\PDO::FETCH_NUM));
    }
    /**
     * Says why nothing may write into an image folder: an image in Recently
     * Deleted still has its files there, or in a folder in it (#3781). A
     * restore of that image would find other files, or none.
     *
     * RecycleBin::itemNeedingAt() has the rule. An image around the folder
     * refuses nothing, as for the live ones: its own files are not in there.
     *
     * A restore between two reads is in neither, so the live images are read
     * again, and one that is new there refuses too. One that was there before
     * does not: images can share a folder (#3532). But a client repeats a
     * refused capture until it lands. So with $since, an image that came back
     * after that time still refuses, or the next try would take its files.
     *
     * A check that fails refuses too. An entry whose folder nobody can know
     * does not: it would refuse every image, not only the one in its folder.
     * The FOG error log names it.
     *
     * @param string $path    the image path of the folder
     * @param array  $places  where the files go, as masterPlaces() gives it
     * @param string $shown   the folder as the text names it
     * @param int    $imageID the image that has the path, 0 for a new one
     * @param string $since   a stored time, '' for none
     * @param bool   $named   false for a text that is stored: nobody knows who
     *                        reads it, so it names no image
     * @param callable|null $liveItems Reads live image rows on the selected pool.
     *
     * @return string|null the text for the user; null when nothing is there
     */
    public static function deletedImageRefusal(
        string $path,
        array $places,
        string $shown,
        int $imageID = 0,
        string $since = '',
        bool $named = true,
        ?callable $liveItems = null
    ): ?string {
        $folder = StorageNode::plainPath($path);
        if ('' === $folder) {
            return null;
        }
        $binNeeds = [];
        try {
            foreach ($places as list($group, $ip, $root)) {
                $live = static function () use ($folder, $group, $ip, $root, $imageID, $liveItems): array {
                    $names = [];
                    $items = null === $liveItems ? StorageNode::itemsAt('image', $group, $ip, $root) : $liveItems();
                    foreach ($items as $row) {
                        if ($row['id'] !== $imageID && 0 === strpos($row['path'] . '/', $folder . '/')) {
                            $names[$row['id']] = $row['name'];
                        }
                    }
                    return $names;
                };
                $before = $live();
                if ($before && '' !== $since) {
                    $before = array_diff_key($before, RecycleBin::restoredSince('image', $since));
                }
                $need = RecycleBin::itemNeedingAt('image', $path, $group, $ip, $root, $binNeeds, true);
                if (null !== $need) {
                    return self::_deletedText($need, $shown, $named);
                }
                foreach (array_diff_key($live(), $before) as $id => $name) {
                    return $named && self::_mayName($id, false)
                        ? sprintf(
                            _('The image "%1$s" now has its files in the folder %2$s. Change the path of this image. Nothing was moved or deleted.'),
                            $name,
                            $shown
                        )
                        : self::refusalText('live', $shown);
                }
            }
        } catch (\Throwable $e) {
            return self::refusalText(self::_deletedUnread($shown, $e), $shown);
        }
        return null;
    }
    /**
     * The text for an image in Recently Deleted that has its files in a folder.
     *
     * @param array  $need  ['id' => int, 'name' => string] of that image
     * @param string $shown the folder as the text names it
     * @param bool   $named as deletedImageRefusal()
     *
     * @return string|null
     */
    private static function _deletedText(array $need, string $shown, bool $named): ?string
    {
        return $named && self::_mayName($need['id'], true)
            ? sprintf(
                _('The image "%1$s" in Recently Deleted still has its files in the folder %2$s. Delete it there for good, or change the path of this image. Nothing was moved or deleted.'),
                $need['name'],
                $shown
            )
            : self::refusalText('deleted', $shown);
    }
    /**
     * deletedImageRefusal() for a copy of an image to another node of this
     * server (#3834). The copy goes to the storage pool of the image there, so
     * the question is about that folder, not about the node's own path.
     *
     * A pass asks this for each image and node, more than once. So the places
     * are read only when an entry has this path, and which disk a live image
     * is on only when one came to this path between the two reads.
     *
     * The answer is a code of refusalText(): a storage node sends it to the
     * main server, which makes the text.
     *
     * @param object     $node     the node record that gets the copy
     * @param string     $root     the root there that the copy writes to
     * @param string     $path     the image path
     * @param int        $imageID  the image
     * @param array|null $left     the folders of other images in it that the
     *                             caller leaves alone, each 'below' of
     *                             foldersInside(). One that is not in the
     *                             list refuses too: it came after the caller
     *                             read them, such as by a restore. null does
     *                             not ask
     * @param array      $binNeeds what the items in Recently Deleted need, as
     *                             RecycleBin::itemNeedingAt() keeps it for a
     *                             pass
     *
     * @return string|null why nothing may be written there; null when it may
     */
    public static function copyRefusal(
        object $node,
        string $root,
        string $path,
        int $imageID,
        ?array $left,
        array &$binNeeds = []
    ): ?string {
        $folder = StorageNode::plainPath($path);
        if ('' === $folder) {
            return null;
        }
        try {
            $before = self::_idsAt($folder, $imageID);
            if (RecycleBin::itemNeedsPath('image', $path, $binNeeds, true)) {
                foreach (StoragePaths::deletedPlaces($node, $root, $imageID) as list($group, $ip, $base)) {
                    if (null !== RecycleBin::itemNeedingAt('image', $path, $group, $ip, $base, $binNeeds, true)) {
                        return 'deleted';
                    }
                }
            }
            // After Recently Deleted: a restore in between is then in one of
            // the two reads.
            $new = array_diff(self::_idsAt($folder, $imageID), $before);
            if ($new && array_intersect($new, array_column(StoragePaths::imagesAtRoot($node, $root, $path, $imageID), 'id'))) {
                return 'live';
            }
            if (null !== $left && array_diff(array_column(self::foldersInside($path, $imageID), 'below'), $left)) {
                return 'inner';
            }
        } catch (\Throwable $e) {
            return self::_deletedUnread($path, $e);
        }
        return null;
    }
    /**
     * The other images with this folder or one in it, on any storage group.
     *
     * @param string $folder  the folder, as plainPath() gives it
     * @param int    $imageID the image that is left out
     *
     * @return int[] the image IDs
     */
    private static function _idsAt(string $folder, int $imageID): array
    {
        $query = self::$DB->link()->prepare('SELECT `imageID`, `imagePath` FROM `images` WHERE `imageID` <> ?');
        $query->execute([$imageID]);
        $ids = [];
        foreach ($query->fetchAll(\PDO::FETCH_NUM) as list($id, $path)) {
            if (0 === strpos(StorageNode::plainPath((string)$path) . '/', $folder . '/')) {
                $ids[] = (int)$id;
            }
        }
        return $ids;
    }
    /**
     * Why nothing may write into an image folder, as a text that names no
     * image: it is stored or shown, and nobody knows who reads it.
     *
     * @param string $code  the reason: a key of _refusalTexts()
     * @param string $shown the folder as the text names it
     *
     * @return string|null null for a code that FOG does not know
     */
    public static function refusalText(string $code, string $shown): ?string
    {
        $text = self::_refusalTexts()[$code] ?? null;
        return null === $text ? null : sprintf($text, $shown);
    }
    /**
     * The codes that refusalText() knows.
     *
     * @return string[]
     */
    public static function refusalCodes(): array
    {
        return array_keys(self::_refusalTexts());
    }
    /**
     * The texts of refusalText(). A code has 16 characters or fewer
     * (imageCopyWaits.icwReason).
     *
     * @return array code => text, with %s for the folder
     */
    private static function _refusalTexts(): array
    {
        return [
            'deleted' => _('An image in Recently Deleted still has its files in the folder %s. Delete it there for good, or change the path of this image. If you do not see it there, ask an administrator. Nothing was moved or deleted.'),
            'live' => _('Another image now has its files in the folder %s. Change the path of this image. Nothing was moved or deleted.'),
            'inner' => _('The folder of another image is now inside the folder %s. The next pass leaves it out. Nothing was moved or deleted.'),
            'unread' => _('FOG could not check whether an image in Recently Deleted has its files in the folder %s. The FOG error log has the cause. Nothing was moved or deleted.'),
            'views' => _('This storage node cannot check whether an image in Recently Deleted has its files in the folder %s: its view of the database is from an older version of FOG. Update the main FOG server first. If it is up to date, run its installer again. Nothing was moved or deleted.')
        ];
    }
    /**
     * The code of the refusal when Recently Deleted cannot be read. The cause
     * goes to the FOG error log only: it can name an image there.
     *
     * @param string     $shown the folder as the log names it
     * @param \Throwable $error the cause
     *
     * @return string for refusalText()
     */
    private static function _deletedUnread(string $shown, \Throwable $error): string
    {
        self::logFault(sprintf('Check of Recently Deleted for the image folder %s: %s', $shown, $error->getMessage()));
        return RecycleBin::OLD_VIEWS === $error->getCode() ? 'views' : 'unread';
    }
    /**
     * May the user read the name of an image or a storage node in a refusal?
     *
     * A client or a service has no user, and its texts have the names. Any
     * other caller with no user does not get them.
     *
     * @param int    $id      the ID
     * @param bool   $deleted whether it is in Recently Deleted. Then the rule
     *                        is that of RecycleBin::listObjects()
     * @param string $type    image or storagenode
     *
     * @return bool false also when the check fails
     */
    private static function _mayName(int $id, bool $deleted, string $type = 'image'): bool
    {
        try {
            if (!self::$FOGUser->isValid()) {
                return defined('FOG_MACHINE_REQUEST');
            }
            return Authorization::can($type . '.view')
                && ($deleted
                    ? Authorization::archivedObjectInScope($type, $id, [])
                    : Authorization::objectInScope($type, $id));
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * Refuses a path in a folder that FOG keeps for itself. save() asks it of
     * a new path, and FileDeleter::deleteOnNode() before a delete (#3643).
     * The two folders are compared as plainPath() gives them: the disk of a
     * node can ignore letter case.
     *
     * @param string $path the image path
     * @param bool   $kept false to allow the names that keptName() knows
     *
     * @throws \InvalidArgumentException when the path is reserved
     *
     * @return void
     */
    public static function assertNotReserved(string $path, bool $kept = true): void
    {
        $stored = $path;
        $path = StorageNode::plainPath($path);
        // <ftppath>/.chunks holds the chunk index of every image on a
        // node (#2487). An image there would mix its files with it.
        if (ImageChunker::CHUNK_DIR === explode('/', trim($path, '/'))[0]) {
            throw new \InvalidArgumentException(
                _('The image path .chunks is reserved for the chunk index'),
                400
            );
        }
        // <ftppath>/.fog-pull holds the temporary files of an HTTPS
        // pull (ADR 0046, step 2). An image there would have its files
        // removed by the pull's own clean-up.
        if (ImagePull::PULL_DIR === explode('/', trim($path, '/'))[0]) {
            throw new \InvalidArgumentException(
                _('The image path .fog-pull is reserved for image replication'),
                400
            );
        }
        // A capture or a delete of an image in one of these folders would
        // replace or remove it (#3695). Before the overlap check of save(),
        // so every writer gives the text of New Image.
        if (in_array(explode('/', $path)[0], self::RESERVED_FOLDERS, true)) {
            throw new \InvalidArgumentException(
                _('Please choose a different filename/path as this is reserved'),
                400
            );
        }
        // A capture keeps replaced copies beside the image folder, and a
        // capture or a delete of that image can delete them (#3494).
        foreach ($kept ? explode('/', $stored) : [] as $folder) {
            $aside = strripos($folder, self::ASIDE);
            if (false !== $aside && null !== self::keptName($folder, substr($folder, 0, $aside))) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image path %s has a folder name that FOG gives to replaced copies of an image. Use a path without .movetmp.'),
                        $stored
                    ),
                    400
                );
            }
        }
    }
    /**
     * Refuses a capture into a folder that the image store of another storage
     * node record of the same machine needs (#3890): the store itself, a
     * folder around it, or a folder in it that something there uses. A storage
     * pool of a record is such a store too.
     *
     * The image paths do not show this. Each is relative to its own store, and
     * one store can be in another. So StoragePaths::folderNeededBy() compares
     * full folders.
     *
     * A record with the same store path can have an image in Recently Deleted
     * in this folder. That one refuses, and its restore does not end that:
     * the rule for $since is that of deletedImageRefusal().
     *
     * A text names an image or a storage node only to a user who may see it.
     * Without the name of the storage node, the FOG error log has it.
     *
     * @param object $node  the node record that the capture lands on: id, name,
     *                      ip, storagegroupID, ftppath
     * @param string $since a stored time, '' for none
     *
     * @throws ImageProtected code 400, also when FOG cannot tell whether two
     *                        records are one machine
     * @throws \Exception     when a read fails, so the caller refuses
     *
     * @return void
     */
    public function assertNoOtherStore(object $node, string $since = ''): void
    {
        $path = (string)$this->get('path');
        $binNeeds = [];
        // The live images with this path that do not count. One that only the
        // second look finds came in between, such as by a restore.
        /** @var \ArrayObject<int, true> $shared */
        $shared = new \ArrayObject();
        $look = function (bool $isFirst) use ($node, $path, $since, &$binNeeds, $shared): ?array {
            $isBack = static function (int $id) use ($since, $shared, $isFirst): bool {
                if ($isFirst) {
                    $shared[$id] = true;
                }
                return !isset($shared[$id]) || ('' !== $since && isset(RecycleBin::restoredSince('image', $since)[$id]));
            };
            return StoragePaths::folderNeededBy(
                $node,
                (string)$node->ftppath,
                $path,
                (int)$this->get('id'),
                $binNeeds,
                false,
                true,
                $isBack
            );
        };
        try {
            // Again: a restore between the reads is in none of them.
            $other = $look(true) ?? $look(false);
        } catch (\DomainException $e) {
            // The text has the address of each of the two records.
            $isNamed = self::_mayName((int)$node->id, false, 'storagenode') && self::_mayName($e->getCode(), false, 'storagenode');
            if (!$isNamed) {
                $this->_logStore($e->getMessage());
            }
            $text = $isNamed
                /* translators: %s is the sentence that gives the reason */
                ? sprintf(_('%s Nothing was moved or deleted.'), $e->getMessage())
                : _('FOG cannot tell whether another storage node is the same machine as the one that gets this capture, and still needs the folder of this image. The FOG error log names that storage node. Correct its address first, or ask an administrator. Nothing was moved or deleted.');
            throw new ImageProtected($text, HTTPResponseCodes::HTTP_BAD_REQUEST, $e);
        } catch (\RuntimeException $e) {
            if (RecycleBin::OLD_VIEWS !== $e->getCode()) {
                throw $e;
            }
            throw new ImageProtected(
                (string)self::refusalText(self::_deletedUnread($path, $e), $path),
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                $e
            );
        }
        if (null === $other) {
            return;
        }
        if ($other['deleted']) {
            $text = (string)self::_deletedText($other, $path, true);
        } elseif (isset($other['store'])) {
            $isNamed = self::_mayName($other['id'], false, 'storagenode');
            if (!$isNamed) {
                $this->_logStore(sprintf('storage node %s (id %d) needs it', $other['name'], $other['id']));
            }
            $text = $isNamed
                ? sprintf(
                    _('The folder of image %1$s is, holds or is part of the image store of storage node %2$s, so a capture of %1$s would remove files that this store needs. Change the image path of %1$s to a folder of its own. Nothing was moved or deleted.'),
                    $this->get('name'),
                    $other['name']
                )
                : sprintf(
                    _('The folder of image %1$s is, holds or is part of the image store of another storage node record, so a capture of %1$s would remove files that this store needs. The FOG error log names that storage node. Change the image path of %1$s to a folder of its own. Nothing was moved or deleted.'),
                    $this->get('name')
                );
        } else {
            $text = sprintf(
                _('The folder of image %1$s is, or contains, the folder of image %2$s in the image store of another storage node record of the same machine, so a capture of %1$s would remove the files of %2$s. Change the image path of %1$s to a folder of its own. Nothing was moved or deleted.'),
                $this->get('name'),
                $other['name']
            );
            if (!self::_mayName($other['id'], false)) {
                self::logFault($text);
                $text = sprintf(
                    _('The folder of image %1$s is, or contains, the folder of another image in the image store of another storage node record of the same machine, so a capture of %1$s would remove the files of that image. Change the image path of %1$s to a folder of its own. Nothing was moved or deleted.'),
                    $this->get('name')
                );
            }
        }
        // The user may not see this image itself (#4673). The text about a
        // deleted image has its own rule: _deletedText().
        if (!$other['deleted']) {
            $text = DeployPolicy::scopedText(
                $text,
                isset($other['store'])
                    ? _('The folder of the image is, holds or is part of the image store of a storage node, so a capture would remove files that this store needs. Change the image path to a folder of its own. Nothing was moved or deleted.')
                    : _('The folder of the image is, or contains, the folder of another image in the image store of another storage node record of the same machine, so a capture would remove the files of that image. Change the image path to a folder of its own. Nothing was moved or deleted.'),
                ['image' => (int)$this->get('id')]
            );
        }
        throw new ImageProtected($text, HTTPResponseCodes::HTTP_BAD_REQUEST);
    }
    /**
     * Logs which storage node stops a capture of this image.
     *
     * @param string $why the reason, with the name of the storage node
     *
     * @return void
     */
    private function _logStore(string $why): void
    {
        self::logFault(sprintf('Capture of image %s into the folder %s: %s', $this->get('name'), $this->get('path'), $why));
    }
    /**
     * The images whose folder is inside a folder, on any storage group.
     *
     * @param string $folder  the image path of the outer folder
     * @param int    $imageID the image that has that folder
     *
     * @throws \Exception when the read fails, so the caller refuses
     *
     * @return array image ID => ['name' => string, 'below' => string], where
     *               below is the path from the outer folder on, as stored
     */
    public static function foldersInside(string $folder, int $imageID): array
    {
        $outer = StorageNode::plainPath($folder);
        if ('' === $outer) {
            return [];
        }
        $query = self::$DB->link()->prepare(
            'SELECT `imageID`, `imageName`, `imagePath` FROM `images` WHERE `imageID` <> ? ORDER BY `imageID`'
        );
        $query->execute([$imageID]);
        $inside = [];
        foreach ($query->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $path)) {
            if (0 !== strpos(StorageNode::plainPath((string)$path), $outer . '/')) {
                continue;
            }
            // With its letter case: this one names a folder on the disk.
            $parts = StorageNode::pathParts((string)$path);
            $inside[(int)$id] = [
                'name' => (string)$name,
                'below' => implode('/', array_slice($parts, substr_count($outer, '/') + 1))
            ];
        }
        return $inside;
    }
    /**
     * The same for a folder on a node, in every image store and storage pool
     * around it (#3890): one folder has another image path in each of them.
     * The machine of a store does not count, so the caller looks on the disk
     * for the folders.
     *
     * @param string $folder  the full path of the folder
     * @param int    $imageID the image that has that folder
     *
     * @throws \Exception when the read fails, so the caller refuses
     *
     * @return array a list of what foldersInside() gives for each image
     */
    public static function foldersInsideStores(string $folder, int $imageID): array
    {
        $full = StorageNode::plainPath($folder);
        $stores = [];
        // Two reads: the tables of an old database can have two collations,
        // and a UNION of those fails.
        foreach ([
            'SELECT `ngmFTPPath`, `ngmRootPath` FROM `nfsGroupMembers`',
            'SELECT `snpFtpPath`, `snpPath` FROM `storageNodePaths`'
        ] as $sql) {
            foreach (self::$DB->link()->query($sql)->fetchAll(\PDO::FETCH_NUM) as $names) {
                foreach ($names as $name) {
                    $stores[] = StorageNode::plainPath((string)$name);
                }
            }
        }
        $inside = [];
        foreach (array_unique($stores) as $store) {
            if ('' === $store || 0 === strpos($full, $store . '/')) {
                $below = ltrim(substr($full, strlen($store)), '/');
                $inside = array_merge($inside, self::foldersInside($below, $imageID));
            }
        }
        return $inside;
    }
    /**
     * The part of a file's path that is not the image's own (#3549): the
     * folder of another image, or a copy that a capture kept (keptName()).
     *
     * @param string $file    a file or a folder, relative to the image folder
     * @param array  $folders the folders of other images in it, each 'below'
     *                        of foldersInside()
     *
     * @return string|null that part, as $file spells it; null when $file is
     *                     the image's own
     */
    public static function insideFolder(string $file, array $folders): ?string
    {
        $plain = StorageNode::plainPath($file) . '/';
        foreach (self::foreignPatterns($folders) as $pattern) {
            if (1 === preg_match('/^' . $pattern . '\//i', $plain, $part)) {
                return implode('/', array_slice(explode('/', $file), 0, substr_count($part[0], '/')));
            }
        }
        return null;
    }
    /**
     * The patterns of what is in an image folder and is not that image's. Each
     * matches a whole path that StorageNode::plainPath() gives. The helper of
     * the HTTPS pull gets them.
     *
     * A kept copy with an image ID is never the image's own, at any depth: a
     * path change moves no files, so its image can be anywhere by now. One
     * with no ID counts only beside the folder of another image. While a
     * capture lands, it can be the only old copy of that image.
     *
     * The two ID files of an image store that is in the folder (StoreId) are
     * FOG's: a copy would name another folder, and the store needs its own. A
     * probe file (StoreProof) is there for a moment only.
     *
     * @param array $folders see insideFolder()
     *
     * @return string[] without anchors, for a regex between two slashes
     */
    public static function foreignPatterns(array $folders): array
    {
        $patterns = [
            '([^\/]+\/)*?[^\/]+' . self::keptPattern(true),
            '([^\/]+\/)*?' . preg_quote(\FOG\Util\StoreId::FILE, '/'),
            '([^\/]+\/)*?' . preg_quote(\FOG\Util\StoreId::COPY, '/'),
            '([^\/]+\/)*?' . \FOG\Util\StoreId::PROBE_PATTERN
        ];
        foreach ($folders as $folder) {
            $patterns[] = preg_quote(StorageNode::plainPath((string)$folder), '/') . '(' . self::keptPattern() . ')?';
        }
        return $patterns;
    }
    /**
     * Finds a kept copy (keptName()) of an image at any depth in a folder on a
     * node, for a caller that moves or deletes that folder as a whole.
     *
     * It is there when the path of its image was inside the folder and then
     * changed: a path change moves no files. So no path in the database names
     * it, and only the disk can tell. A copy counts while its image exists or
     * is in Recently Deleted: a restore needs it (#3735). A copy whose delete
     * began (ImageArchiveStore::DROP) is of no more use, and the name without
     * an ID names no image, so neither counts.
     *
     * A link is not followed: the move and the delete take the link, not what
     * it points to. The chunk stores hold no image folder and many files.
     *
     * @param object $ssh      the open session to the node
     * @param string $folder   the full path of the folder on the node
     * @param int    $groupId  the node's group
     * @param string $ip       the node's address
     * @param string $nodePath the node's image path (ftppath), which $folder
     *                         starts with
     * @param int    $imageID  an image whose own copies do not count, 0 for
     *                         none
     * @param array  $binNeeds what the items in Recently Deleted need, as
     *                         RecycleBin::itemNeedingAt() keeps it for a pass
     *
     * @throws \Exception when a folder, the images or Recently Deleted cannot
     *                    be read, so the caller refuses
     *
     * @return array|null ['id' => int, 'name' => string, 'path' => string,
     *                    'binned' => bool, true when the image is in Recently
     *                    Deleted] of the first copy, or null. One of an image
     *                    that exists comes before one with 'binned'
     */
    public static function keptCopyInside(
        $ssh,
        string $folder,
        int $groupId,
        string $ip,
        string $nodePath,
        int $imageID = 0,
        array &$binNeeds = []
    ): ?array {
        $nameOf = static function (int $id): ?string {
            $owner = self::$DB->link()->prepare('SELECT `imageName` FROM `images` WHERE `imageID` = ?');
            $owner->execute([$id]);
            $name = $owner->fetchColumn();
            return false === $name ? null : (string)$name;
        };
        $isFolder = static function (string $path) use ($ssh): bool {
            $stat = @$ssh->sftp_lstat($path);
            if (false === $stat && !$ssh->isGone($path)) {
                throw new \Exception(sprintf(_('The folder %s cannot be read.'), $path));
            }
            return is_array($stat) && 0040000 === ((int)($stat['mode'] ?? 0) & 0170000);
        };
        $folder = rtrim($folder, '/');
        $root = rtrim($nodePath, '/') . '/';
        $todo = $isFolder($folder) ? [$folder] : [];
        $binned = null;
        while ($todo) {
            $path = array_pop($todo);
            $names = $ssh->listDir($path);
            if (null === $names) {
                throw new \Exception(sprintf(_('The folder %s cannot be read.'), $path));
            }
            foreach ($names as $name) {
                $name = (string)$name;
                $inner = $path . '/' . $name;
                if (in_array($name, [ImageChunker::CHUNK_DIR, ImagePull::PULL_DIR], true) || !$isFolder($inner)) {
                    continue;
                }
                $todo[] = $inner;
                $copy = self::keptName($name, (string)substr($name, 0, (int)strripos($name, self::ASIDE)));
                if (!$copy || $copy['drop'] || $copy['image'] < 1 || $copy['image'] === $imageID) {
                    continue;
                }
                $of = $nameOf($copy['image']);
                if (null === $of && null === $binned) {
                    $need = RecycleBin::itemNeedingAt('image', substr($inner, strlen($root)), $groupId, $ip, $nodePath, $binNeeds);
                    if (null !== $need) {
                        // Goes on: a copy of an image that exists comes first.
                        $binned = $need + ['path' => $inner, 'binned' => true];
                        continue;
                    }
                    // Again: a restore between the two reads is in neither.
                    $of = $nameOf($copy['image']);
                }
                if (null !== $of) {
                    return ['id' => $copy['image'], 'name' => $of, 'path' => $inner, 'binned' => false];
                }
            }
        }
        return $binned;
    }
    /**
     * Finds an image that uses a folder at a node's location, or a folder
     * in it.
     *
     * FOGFileDeleter asks this before it deletes an image folder on a node.
     * The image can be a new one with the path of an image in Recently Deleted,
     * or a restored one that shares the folder (#3158).
     * StorageNode::itemsAt() says which images count: disabled ones and those
     * of any site do. Letter case does not matter: see plainPath().
     * The copies a capture kept beside an image (keptName()) are used too
     * (#3494). The ID in the name says whose copy it is: that image uses it
     * for as long as it is there, whatever its path is now. A name with no ID
     * goes by the path.
     * It answers only for this group, address and store.
     * StoragePaths::folderNeededBy() asks the other storage node records and
     * pools of the same machine.
     *
     * @param string $folder        the folder the delete would remove
     * @param int    $groupId       the node's group
     * @param string $ip            the node's address
     * @param string $path          the node's image path (ftppath)
     * @param bool   $kept          false to ask only for the folders
     *                              themselves, not for the copies kept beside
     *                              them
     * @param int    $exceptImageID an image that does not count, 0 for none.
     *                              Every other image still does
     *
     * @throws \Exception when the read fails, so the caller refuses
     *
     * @return array|null ['id' => int, 'name' => string] of the lowest match,
     *                    or null
     */
    public static function folderUsedAt(
        string $folder,
        int $groupId,
        string $ip,
        string $path,
        bool $kept = true,
        int $exceptImageID = 0
    ): ?array {
        $folder = StorageNode::plainPath($folder);
        $copy = $kept ? self::keptName($folder, (string)substr($folder, 0, (int)strripos($folder, self::ASIDE))) : null;
        if ($copy && $copy['image'] > 0 && $copy['image'] !== $exceptImageID) {
            $owner = self::$DB->link()->prepare('SELECT `imageName` FROM `images` WHERE `imageID` = ?');
            $owner->execute([$copy['image']]);
            $name = $owner->fetchColumn();
            if (false !== $name) {
                return ['id' => $copy['image'], 'name' => (string)$name];
            }
        }
        foreach (StorageNode::itemsAt('image', $groupId, $ip, $path) as $row) {
            // Skipped here, not in the answer: another image can be behind it.
            if ($row['id'] === $exceptImageID) {
                continue;
            }
            if (0 === strpos($row['path'] . '/', $folder . '/')
                || ($copy && $copy['image'] < 1 && null !== self::keptName($folder, $row['path']))
            ) {
                return ['id' => $row['id'], 'name' => $row['name']];
            }
        }
        return null;
    }
    /**
     * Reads the name of a copy that a capture kept beside an image (#3494):
     *
     * - <image>.movetmp: the replaced copy while the new one lands. It names
     *   no image. When a request ends there and another image takes the path,
     *   the next capture of that image takes the copy for its own.
     * - <image>.movetmp.img<ID>.gen<G>, or .gen<G>.<n> when that name was
     *   taken: the copy of generation G of the image with that ID, which the
     *   archive could not take. The ID stays right when the image gets
     *   another path and a new image gets this one.
     * - Each of them with ImageArchiveStore::DROP: a delete of it began.
     *
     * The whole name must match, so an image with a longer name is not one.
     * With no image folder there is no kept name: a caller cuts the name at
     * ASIDE, and has '' when it is not there. PHP 7.4 also warns about
     * strpos() with an empty needle.
     *
     * A change of the image path moves no files: the image folder stays at
     * the old path, and so do its kept copies.
     *
     * @param string $name  the name or the path of a folder
     * @param string $image the image folder, in the same form
     *
     * @return array|null ['image' => int, 0 for none, 'generation' => int, -1
     *                    for none, 'number' => int, 'drop' => bool]; null when
     *                    it is no such name
     */
    public static function keptName(string $name, string $image): ?array
    {
        if ('' === $image
            || 0 !== strpos($name, $image)
            || 1 !== preg_match(
                '/^' . self::keptPattern() . '$/Di',
                substr($name, strlen($image)),
                $part
            )
        ) {
            return null;
        }
        return [
            'image' => (int)($part[2] ?? 0),
            'generation' => '' === ($part[3] ?? '') ? -1 : (int)$part[3],
            'number' => (int)($part[5] ?? 0),
            'drop' => '' !== ($part[6] ?? '')
        ];
    }
    /**
     * The pattern of what keptName() reads after the image folder. lftp gets
     * it too, so it has only what a POSIX extended regex knows.
     *
     * @param bool $withID true for the names with an image ID only (#3549)
     *
     * @return string without anchors, for a regex between two slashes
     */
    public static function keptPattern(bool $withID = false): string
    {
        return preg_quote(self::ASIDE, '/')
            . '(\.img([0-9]+)\.gen([0-9]+)(\.([0-9]+))?)' . ($withID ? '' : '?')
            . '(' . preg_quote(ImageArchiveStore::DROP, '/') . ')?';
    }
    /**
     * Loads hosts
     *
     * @return void
     */
    protected function loadHosts()
    {
        $this->_loadHostIds('host', ['imageID' => $this->get('id')]);
    }
    /**
     * Add hosts to image object
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Remove hosts from image object
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Loads storage groups with this object
     *
     * @return void
     */
    protected function loadStoragegroups()
    {
        $find = ['imageID' => $this->get('id')];
        $groups = Route::getIds(
            'imageassociation',
            $find,
            'storagegroupID'
        );
        $this->_holdStorageGroups((array)$groups);
    }
    /**
     * Adds groups to this object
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
     * Removes groups from this object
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
     * Gets the storage group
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
        // An edition is in no group (#3571), and getPrimaryGroup() would save
        // a row for it. The lowest group is the answer of an image in no group.
        if (WimEdition::isEdition($this)) {
            return new StorageGroup(self::minId($groupids));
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
     * Returns the OS object
     *
     * @return object
     */
    public function getOS()
    {
        return $this->get('os');
    }
    /**
     * Returns the OS family (windows, macos, linux, other) for this image.
     * FOS reads the family from here, not from a list of osIDs. Empty when
     * the image has no valid OS; FOS reads that as "not sent".
     *
     * @return string
     */
    public function getOSFamily()
    {
        $OS = $this->getOS();
        return $OS->isValid() ? $OS->get('family') : '';
    }
    /**
     * Returns the ImageType object
     *
     * @return object
     */
    public function getImageType()
    {
        return $this->get('imagetype');
    }
    /**
     * Returns the ImagePartitionType object
     *
     * @return object
     */
    public function getImagePartitionType()
    {
        return $this->get('imagepartitiontype');
    }
    /**
     * Returns the Architecture object
     *
     * @return Architecture
     */
    public function getArch()
    {
        return $this->get('arch');
    }
    /**
     * Returns the partition type
     *
     * @return string
     */
    public function getPartitionType()
    {
        return $this->getImagePartitionType()->get('type');
    }
    /**
     * Gets the image's primary group
     *
     * @param int $groupID the group id to check
     * @param int $imageID the image id to check
     *
     * @return bool
     */
    public static function getPrimaryGroup($groupID, $imageID)
    {
        if (!$imageID) {
            return true;
        }
        return self::_isPrimaryGroup(
            $groupID,
            $imageID,
            'imageID',
            'imageassociation',
            'ImageAssociation'
        );
    }
    /**
     * Is a group the one replication copies this image from? (#2961)
     *
     * The group that holds the newest copy, else the primary group. The
     * replicator asks this where it used to ask getPrimaryGroup(). It runs
     * getPrimaryGroup() first, which sets the flag of an image with no primary
     * group (on the main server only), as the replicator always did.
     *
     * @param int $groupID the group id to check
     * @param int $imageID the image id to check
     *
     * @return bool
     */
    public static function isReplicationSource($groupID, $imageID)
    {
        self::getPrimaryGroup($groupID, $imageID);
        return ImageSource::isSource((int)$groupID, (int)$imageID);
    }
    /**
     * The group replication copies this image from (#2961)
     *
     * @param int $imageID the image id
     *
     * @return int 0 when the image has no group
     */
    public static function replicationSourceGroupID($imageID)
    {
        return ImageSource::sourceGroupID((int)$imageID);
    }
    /**
     * Gets the primary storage group.
     *
     * @return object
     */
    public function getPrimaryStorageGroup()
    {
        $groupids = Route::getIds(
            'imageassociation',
            [
                'imageID' => $this->get('id'),
                'storagegroupID' => $this->get('storagegroups'),
                'primary' => [1],
            ],
            'storagegroupID'
        );
        if (count($groupids ?: []) < 1) {
            $groupid = self::minId($this->get('storagegroups'));
        } else {
            $groupid = self::minId($groupids);
        }
        return new StorageGroup($groupid);
    }
    /**
     * The enabled master node of the primary storage group, or null.
     *
     * @return int|null
     */
    public function masterNodeID(): ?int
    {
        return StorageNode::groupMasterID((int)$this->getPrimaryStorageGroup()->get('id'));
    }
    /**
     * The storage pool that is recorded for this image on masterNodeID(), or
     * null when the image follows the default pool.
     *
     * @return int|null
     */
    public function storagePoolID(): ?int
    {
        $nodeID = $this->masterNodeID();
        return null === $nodeID ? null : StoragePools::assignedPool((int)$this->get('id'), $nodeID);
    }
    /**
     * Sets the primary group for the image
     *
     * @param int $groupID the id to set as primary
     * @param int $imageID the id to use with primary group
     *
     * @return bool whether every row was written
     */
    public static function setPrimaryGroup($groupID, $imageID)
    {
        return self::_setPrimaryGroup(
            $groupID,
            $imageID,
            'imageID',
            'imageassociation',
            'ImageAssociation'
        );
    }
}
