<?php
/**
 * Imports a WIM file that an admin copied to an image's folder (#3574).
 *
 * PHP version 7.4+
 *
 * @category WimImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\Architecture;
use FOG\Items\Image;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\UploadToken;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Service\ImageVerify;

/**
 * Reads the editions of `image.wim` and stores the one to deploy.
 *
 * The file stays where the admin copied it: the folder of the image, in its
 * storage pool on the master node of the group that holds the newest copy. An
 * import is a new generation of the image, so no old verified copy lets it deploy.
 *
 * A refusal is an \Exception with code 404, 409 or 400 and a text for the
 * admin. A fault has code 500 and no detail. The caller checks the permission
 * and the object scope.
 *
 * An edition (WimEdition, #3571) has no folder: read() and place() use the
 * folder of its owner, and import() chooses an index there. This class checks
 * the object scope of the owner. Out of scope is answered as a missing image.
 *
 * @category WimImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WimImport extends FOGBase
{
    /**
     * The name that a WIM deploy reads.
     *
     * @var string
     */
    const FILE = 'image.wim';
    /**
     * The file that a FOG capture writes beside it, and an import does not.
     *
     * @var string
     */
    const CAPTURE_FILE = 'image.json';
    /**
     * The most bytes of it that FOG reads. A capture writes a few hundred.
     *
     * @var int
     */
    const CAPTURE_MAX = 65536;
    /**
     * Seconds an import waits for a capture or another import in the folder.
     *
     * @var int
     */
    const LOCK_WAIT = 5;
    /**
     * The file type bits of a mode, and two of their values.
     */
    const TYPE_MASK = 0170000;
    const TYPE_FOLDER = 0040000;
    const TYPE_FILE = 0100000;

    /**
     * Reads the editions. It changes nothing on the node or in the database.
     *
     * It does not check that the web server can read the file: import() does,
     * and corrects it.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array ['folder', 'nodeName', 'fileBytes', 'fileId' (for
     *               import()), 'index' (0 when the image has no imported
     *               file, or is an edition that is not current), 'editions'
     *               (WimFile::parse())]
     */
    public static function read(int $imageID): array
    {
        return self::guard(static function () use ($imageID) {
            return self::_read($imageID);
        });
    }
    /**
     * The body of read().
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array as read()
     */
    private static function _read(int $imageID): array
    {
        $Image = self::image($imageID);
        if (WimEdition::isEdition($Image)) {
            return array_merge(
                self::_read(WimEdition::requireOwnerID($Image)),
                ['index' => self::importedIndex($Image)]
            );
        }
        list($Node, $pool) = self::_node($Image);
        $folder = self::_folder($Image, $Node);
        try {
            self::_connect($Node, $pool);
            $file = self::_checkFolder($Node, $folder)['file'];
            $editions = self::_editions($Node, $folder, $file);
        } finally {
            self::$FOGSSH->disconnect();
        }
        return [
            'folder' => $folder,
            'nodeName' => (string)$Node->get('name'),
            'fileBytes' => (int)$file['size'],
            'fileId' => self::_fileId($Node, $folder, $file),
            'index' => self::importedIndex($Image),
            'editions' => $editions
        ];
    }
    /**
     * Names one state of the file, so import() can refuse another one. A
     * client sends it back as it is, so what is in it can change.
     *
     * @param StorageNode $Node   The node.
     * @param string      $folder The folder.
     * @param array       $file   The stat of image.wim.
     *
     * @return string
     */
    private static function _fileId(StorageNode $Node, string $folder, array $file): string
    {
        return hash(
            'sha256',
            implode("\0", [(int)$Node->get('id'), $folder, (int)$file['size'], (int)$file['mtime']])
        );
    }
    /**
     * Is this the file that the last import read (#3730)?
     *
     * The size and the time must both be those of the import, as the first
     * verification asks (ImageVerify::verifyFolder()). It refuses a file with
     * another time for good, so to wait would not help.
     *
     * @param Image  $Image  The image that holds the file.
     * @param string $fileId The 'fileId' of the file as it is now.
     *
     * @throws \Exception as read()
     *
     * @return bool false too when no file is on record for this generation
     */
    public static function isImportedFile(Image $Image, string $fileId): bool
    {
        $imageID = (int)$Image->get('id');
        $file = (new ImageArchiveManager())->importedWimFile($imageID, (int)$Image->get('generation'));
        if ([] === $file) {
            return false;
        }
        list($Node) = self::_node($Image);
        return $fileId === self::_fileId($Node, self::_folder($Image, $Node), $file);
    }
    /**
     * Refuses an index that was selected in another file.
     *
     * @param string|null $given The 'fileId' that the caller has. null does
     *                           not ask.
     * @param string      $now   The 'fileId' of the file as it is now.
     *
     * @throws \Exception
     *
     * @return void
     */
    public static function assertSameFile(?string $given, string $now): void
    {
        if (null !== $given && $given !== $now) {
            throw self::_refuse(_('The folder or the file changed after Read file. Click Read file again, then select the index.'));
        }
    }
    /**
     * Stores the index to deploy, and marks the node due for a verification.
     *
     * @param int         $imageID The image.
     * @param int         $index   The index in the file.
     * @param string|null $fileId  The 'fileId' that read() gave when the
     *                             index was selected. Another file now is
     *                             refused. null does not ask.
     *
     * @throws \Exception
     *
     * @return array ['index', 'name', 'appliedBytes', 'generation']
     */
    public static function import(int $imageID, int $index, ?string $fileId = null): array
    {
        return self::guard(static function () use ($imageID, $index, $fileId) {
            return WimEdition::isEdition(self::image($imageID))
                ? WimEdition::choose($imageID, $index, $fileId)
                : self::_lockAndImport($imageID, $index, $fileId);
        });
    }
    /**
     * The body of import().
     *
     * @param int         $imageID The image.
     * @param int         $index   The index in the file.
     * @param string|null $fileId  As import().
     *
     * @throws \Exception
     *
     * @return array as import()
     */
    private static function _lockAndImport(int $imageID, int $index, ?string $fileId): array
    {
        $Image = self::image($imageID);
        list($Node) = self::_node($Image);
        $folder = self::_folder($Image, $Node);
        // The locks of a capture and a pull: a pull of this image into another
        // storage group holds the image, not this folder (#3577).
        $free = StorageNode::lockImageFiles($imageID, (string)$Node->get('ip'), $folder, self::LOCK_WAIT);
        if (null === $free) {
            throw self::_busy($Image);
        }
        try {
            // A capture that had the lock can have changed the image, its
            // path or its newest copy. The storage pool can be another one too.
            $nodeID = (int)$Node->get('id');
            $Image = self::image($imageID);
            list($Node, $pool) = self::_node($Image);
            if ($nodeID !== (int)$Node->get('id') || $folder !== self::_folder($Image, $Node)) {
                throw self::_changed($Image);
            }
            self::_checkFree($Image, $Node, $folder);
            return self::_import($Image, $Node, $pool, $folder, $index, $fileId);
        } finally {
            $free();
        }
    }
    /**
     * Where an image.wim for this image goes.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception as read(), when it can go nowhere now
     *
     * @return array ['folder', 'nodeName']
     */
    public static function place(int $imageID): array
    {
        return self::guard(static function () use ($imageID) {
            $Image = self::image($imageID);
            if (WimEdition::isEdition($Image)) {
                return self::place(WimEdition::requireOwnerID($Image));
            }
            list($Node) = self::_node($Image);
            return [
                'folder' => self::_folder($Image, $Node),
                'nodeName' => (string)$Node->get('name')
            ];
        });
    }
    /**
     * The index of the imported file that an image deploys.
     *
     * @param Image $Image The image.
     *
     * @return int 0 for a FOG capture, and for an edition that is not current
     */
    public static function importedIndex(Image $Image): int
    {
        if (WimEdition::isEdition($Image) && !WimEdition::isCurrent($Image)) {
            return 0;
        }
        return (int)$Image->get('wimAppliedBytes') > 0 ? (int)$Image->get('wimIndex') : 0;
    }
    /**
     * Why an imported file gets no checksums, so that no deploy uses it.
     *
     * @return string
     */
    public static function changedText(): string
    {
        return _('image.wim changed after it was imported, or its storage group has another master node now. This image cannot be deployed until you import the file again.');
    }
    /**
     * Does a WIM image have a file that FOG did not capture or import (#3619)?
     *
     * A FOG capture always has an image.json beside its image.wim. Without
     * one and with no import on record, a deploy would use index 1 of a file
     * that nobody checked. The image.json of an old capture can stay beside
     * another image.wim, so its wim_bytes must be the size of this one: the
     * rule of fogwinpe.ps1 (Invoke-FogDeploy).
     *
     * @param string      $engine       The engine of the image.
     * @param int         $appliedBytes Its wimAppliedBytes, 0 for no import.
     * @param array       $files        Its files, relative path =>
     *                                  ['size' => bytes].
     * @param string|null $capture      The text of its image.json; null when
     *                                  the caller has only the names, and
     *                                  then a file with that name is enough.
     *
     * @return bool
     */
    public static function isUnknown(string $engine, int $appliedBytes, array $files, ?string $capture = null): bool
    {
        if (ImagingEngine::WIM !== $engine || $appliedBytes > 0) {
            return false;
        }
        if (!isset($files[self::CAPTURE_FILE])) {
            return true;
        }
        if (null === $capture) {
            return false;
        }
        $json = json_decode($capture, true);
        $bytes = is_array($json) ? ($json['wim_bytes'] ?? null) : null;
        return !is_int($bytes) || $bytes < 1 || $bytes !== (int)($files[self::FILE]['size'] ?? 0);
    }
    /**
     * Why such a file gets no checksums.
     *
     * @return string
     */
    public static function unknownText(): string
    {
        return _('FOG did not capture this WIM image, and has no record of an import. This image cannot be deployed until you click Read file and then Import on its WIM File tab.');
    }
    /**
     * The audit row of an import, one shape for the page and the API.
     *
     * @param int    $imageID The image.
     * @param string $name    The name of the image.
     * @param int    $index   The index that was imported.
     *
     * @return array
     */
    public static function auditRow(int $imageID, string $name, int $index): array
    {
        return [
            'type' => Audit::IMAGE_WIM_IMPORTED,
            'subjectType' => 'image',
            'subjectID' => $imageID,
            'subjectLabel' => $name,
            'permission' => 'image.edit',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('index %d', $index)
        ];
    }
    /**
     * Runs the work, and hides what is not a refusal.
     *
     * A database error can name a table or a value. It goes to the log, and
     * the caller answers a 500 with the text of every internal error.
     *
     * Every query throws here. By default a failed read answers no rows, and
     * ImageSource::isLanding() would then say that no capture is landing.
     *
     * @param callable $work  The work.
     * @param string   $label What the log names the work.
     *
     * @throws \Exception
     *
     * @return mixed what the work returns
     */
    public static function guard(callable $work, string $label = 'WIM import')
    {
        $refusals = [
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            HTTPResponseCodes::HTTP_NOT_FOUND,
            HTTPResponseCodes::HTTP_CONFLICT
        ];
        $throwing = PDODB::$throwOnQueryError;
        PDODB::$throwOnQueryError = true;
        try {
            return $work();
        } catch (\Exception $e) {
            // The code of a \PDOException is an SQLSTATE text, never one of
            // these numbers.
            if (in_array($e->getCode(), $refusals, true)) {
                throw $e;
            }
            Problem::logInternal($e, $label);
            throw new \Exception(
                Problem::genericText(),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                $e
            );
        } finally {
            PDODB::$throwOnQueryError = $throwing;
        }
    }
    /**
     * The image, when a WIM file can be imported to it.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return Image
     */
    public static function image(int $imageID): Image
    {
        $Image = self::stored($imageID);
        if (ImagingEngine::WIM !== $Image->get('engine')) {
            throw self::_refuse(_('Only a WIM image can import a WIM file.'));
        }
        $refusal = ImagingEngine::dataRefusal($Image, true);
        if ('' !== $refusal) {
            throw self::_refuse($refusal);
        }
        return $Image;
    }
    /**
     * The image, when it is there.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return Image
     */
    public static function stored(int $imageID): Image
    {
        $Image = new Image($imageID);
        // An old row with no path is not valid either, but it is there. The
        // text for its path says what to correct (_folder()).
        $noPath = '' !== (string)$Image->get('name') && '' === trim((string)$Image->get('path'));
        if (!$noPath && !$Image->isValid()) {
            throw new \Exception(_('No such image.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        return $Image;
    }
    /**
     * The master node of the group that holds the newest copy.
     *
     * @param Image $Image The image.
     *
     * @throws \Exception
     *
     * @return array [the node, with the FTP path of the store of the image,
     *               and the pool, both from _useStore()]
     */
    private static function _node(Image $Image): array
    {
        $imageID = (int)$Image->get('id');
        $Node = null;
        $Group = new StorageGroup(ImageSource::sourceGroupID($imageID));
        if ($Group->isValid()) {
            try {
                $Node = $Group->getMasterStorageNode();
            } catch (\RuntimeException $e) {
                // A database error is one of these.
                throw $e;
            } catch (\Exception $e) {
                // The group has no node at all.
                $Node = null;
            }
        }
        // getMasterStorageNode() falls back to a node that is no master.
        if (null === $Node
            || 1 !== (int)$Node->get('isMaster')
            || 1 !== (int)$Node->get('isEnabled')
        ) {
            throw self::_refuse(_('The storage group with the newest copy of this image has no enabled master node.'));
        }
        if (ImageSource::isLanding($imageID)) {
            throw self::_refuse(_('A capture of this image is still landing. Try again when it is done.'));
        }
        return [$Node, self::_useStore($Image, $Node)];
    }
    /**
     * Points the node at the store that holds the image (#3996), as
     * Task::pinnedCaptureNode() does for a capture. Nothing saves this node.
     *
     * @param Image       $Image The image.
     * @param StorageNode $Node  The node. It gets the FTP path of the pool.
     *
     * @throws \Exception with the reason, when the image has no store now
     *
     * @return array|null the pool for _connect(), as StoragePaths::capturePool()
     *                    gives it. null for the main folder of the node
     */
    private static function _useStore(Image $Image, StorageNode $Node): ?array
    {
        try {
            $root = StoragePaths::placement($Image, $Node)['ftppath'];
            $poolID = StoragePaths::capturePlacement($Image, $Node);
            $pool = null === $poolID ? null : StoragePaths::capturePool((int)$Node->get('id'), $poolID);
        } catch (\PDOException $e) {
            // A database error is one of the next type, with no text to show.
            throw $e;
        } catch (\RuntimeException $e) {
            throw self::_refuse($e->getMessage());
        }
        // Three reads. When they do not agree, the store changed in between.
        if (rtrim($root, '/') !== rtrim($pool['ftppath'] ?? (string)$Node->get('ftppath'), '/')) {
            throw self::_changed($Image);
        }
        if (null !== $pool) {
            $Node->set('ftppath', $pool['ftppath']);
        }
        return $pool;
    }
    /**
     * The folder of the image on the node.
     *
     * @param Image       $Image The image.
     * @param StorageNode $Node  The node, from _node().
     *
     * @throws \Exception
     *
     * @return string
     */
    private static function _folder(Image $Image, StorageNode $Node): string
    {
        $folder = ImageVerify::imageFolder($Node->get('ftppath'), $Image->get('path'));
        if (null === $folder) {
            throw self::_refuse(
                _('The path of this image is not a folder inside the image store. Correct the path first.')
            );
        }
        return $folder;
    }
    /**
     * Refuses when another image or a task uses the folder.
     *
     * @param Image       $Image  The image.
     * @param StorageNode $Node   The node.
     * @param string      $folder The folder.
     *
     * @throws \Exception
     *
     * @return void
     */
    private static function _checkFree(Image $Image, StorageNode $Node, string $folder): void
    {
        $imageID = (int)$Image->get('id');
        $path = StorageNode::plainPath((string)$Image->get('path'));
        $others = StoragePaths::imagesAtRoot(
            (object)[
                'id' => (int)$Node->get('id'),
                'name' => (string)$Node->get('name'),
                'ip' => (string)$Node->get('ip'),
                'storagegroupID' => (int)$Node->get('storagegroupID'),
                'ftppath' => (string)$Node->get('ftppath')
            ],
            (string)$Node->get('ftppath'),
            $path,
            $imageID
        );
        foreach ($others as $other) {
            // It lists the images in a folder below too. Those do not count.
            if ($path === $other['path']) {
                throw self::_refuse(
                    sprintf(
                        _('Another image uses the folder %s. Give this image a folder of its own.'),
                        $folder
                    )
                );
            }
        }
        self::_checkTasks($Image);
    }
    /**
     * Refuses an image with an active task.
     *
     * @param Image $Image The image.
     * @param bool  $hold  as Image::hasActiveTask()
     *
     * @throws \Exception
     *
     * @return void
     */
    private static function _checkTasks(Image $Image, bool $hold = false): void
    {
        if ($Image->hasActiveTask($hold)) {
            throw self::_refuse(_('This image has an active task. Wait for it or cancel it, then import again.'));
        }
    }
    /**
     * The part of an import that runs under the locks.
     *
     * @param Image       $Image  The image.
     * @param StorageNode $Node   The node.
     * @param array|null  $pool   As _connect().
     * @param string      $folder The folder.
     * @param int         $index  The index in the file.
     * @param string|null $fileId As import().
     *
     * @throws \Exception
     *
     * @return array as import()
     */
    private static function _import(
        Image $Image,
        StorageNode $Node,
        ?array $pool,
        string $folder,
        int $index,
        ?string $fileId
    ): array {
        // The modes to put back when the import does not finish.
        $modes = [];
        try {
            self::_connect($Node, $pool);
            $found = self::_checkFolder($Node, $folder);
            self::assertSameFile($fileId, self::_fileId($Node, $folder, $found['file']));
            $edition = self::edition(self::_editions($Node, $folder, $found['file']), $index);
            self::_openToWebServer($Node, $folder, $found['folder'], 05, $modes);
            self::_openToWebServer($Node, $folder . '/' . self::FILE, $found['file'], 04, $modes);
            $bytes = (int)self::_ssh($Node, static function () use ($folder) {
                return self::$FOGSSH->size($folder);
            });
            // size() gives 0 for what it cannot read.
            if ($bytes < (int)$found['file']['size']) {
                throw self::_unreadable($Node, "no size of $folder");
            }
            return self::_store($Image, $Node, $edition, $bytes, $found['file']);
        } catch (\Throwable $e) {
            self::_putBack($Node, $pool, $modes);
            throw $e;
        } finally {
            self::$FOGSSH->disconnect();
        }
    }
    /**
     * Stores the import. One failure rolls all of it back.
     *
     * @param Image       $Image   The image.
     * @param StorageNode $Node    The node that holds the file.
     * @param array       $edition The row of WimFile::parse().
     * @param int         $bytes   The size of the folder.
     * @param array       $file    The stat of the file that was read.
     *
     * @throws \Throwable
     *
     * @return array as import()
     */
    private static function _store(
        Image $Image,
        StorageNode $Node,
        array $edition,
        int $bytes,
        array $file
    ): array {
        $imageID = (int)$Image->get('id');
        $generation = (int)$Image->get('generation') + 1;
        $archID = '' === $edition['arch'] ? 0 : (int)Architecture::idFromName($edition['arch']);
        self::$DB->transaction(
            static function () use ($Image, $Node, $edition, $bytes, $file, $imageID, $generation, $archID) {
                // An edit of the image takes no folder lock. With another
                // path or generation, this index is not of its file.
                $row = self::$DB->link()->prepare(
                    'SELECT `imagePath`, `imageGeneration`, `imageDataState` FROM `images` WHERE `imageID` = ? FOR UPDATE'
                );
                $row->execute([$imageID]);
                $stored = $row->fetch(\PDO::FETCH_NUM);
                $row->closeCursor();
                // The change of the engine can start after image() (#3643).
                $refusal = $stored ? ImagingEngine::stateRefusal($stored[2]) : '';
                if ('' !== $refusal) {
                    throw self::_refuse($refusal);
                }
                if (!$stored
                    || (string)$Image->get('path') !== (string)$stored[0]
                    || $generation !== (int)$stored[1] + 1
                ) {
                    throw self::_changed($Image);
                }
                // Again: a task can have come while the file was read (#3619).
                self::_checkTasks($Image, true);
                $saved = $Image
                    ->set('wimIndex', $edition['index'])
                    ->set('wimAppliedBytes', $edition['appliedBytes'])
                    ->set('srvsize', $bytes)
                    ->set('archID', $archID > 0 ? $archID : null)
                    ->set('generation', $generation)
                    ->set('dataState', ImagingEngine::DATA_READY)
                    ->save();
                if (!$saved) {
                    throw new \RuntimeException('WIM import: the image was not saved');
                }
                // ImageVerify builds the manifest only from this same file.
                (new ImageArchiveManager())->recordCaptureSettings(
                    $Image,
                    ['size' => (int)$file['size'], 'mtime' => (int)$file['mtime']]
                );
                (new ImageManifestFileManager())->purgeOlder($imageID, $generation);
                // Always, not only under the settings that a capture asks:
                // without a manifest of this generation, no deploy can run.
                if (false === (new ImageVerificationManager())->markDue($imageID, (int)$Node->get('id'))) {
                    throw new \RuntimeException('WIM import: the node was not marked for verification');
                }
            }
        );
        return [
            'index' => $edition['index'],
            'name' => $edition['name'],
            'appliedBytes' => $edition['appliedBytes'],
            'generation' => $generation
        ];
    }
    /**
     * Opens the SSH session to the node, and checks the pool before a read.
     *
     * @param StorageNode $Node The node.
     * @param array|null  $pool The pool of the image, from _node().
     *
     * @throws \Exception
     *
     * @return void
     */
    private static function _connect(StorageNode $Node, ?array $pool): void
    {
        self::$FOGSSH->username = $Node->get('user');
        self::$FOGSSH->password = $Node->get('pass');
        self::$FOGSSH->host = $Node->get('ip');
        $open = self::_ssh($Node, static function () use ($Node) {
            return self::$FOGSSH->connect('', $Node->sshPort());
        });
        if (!$open) {
            // connect() keeps its error, and says only the stage: a wrong
            // address or a wrong password.
            throw self::_unreadable($Node, self::$FOGSSH->failureText('SSH failed at: ' . self::$FOGSSH->lastFailure()));
        }
        // Without the mount, its folder is an empty one on another disk.
        $isMounted = null === $pool || self::_ssh($Node, static function () use ($pool) {
            return self::$FOGSSH->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['uuid']);
        });
        if (!$isMounted) {
            self::logFault(
                sprintf(
                    'WIM import: storage node %s: the storage pool %s is not mounted with the filesystem UUID %s, its FTP path %s is another folder, or the FOG user cannot run commands there',
                    $Node->get('name'),
                    $pool['path'],
                    $pool['uuid'],
                    $pool['ftppath']
                )
            );
            throw self::_refuse(_('The storage pool is not mounted'));
        }
    }
    /**
     * Checks the folder and what is in it.
     *
     * @param StorageNode $Node   The node.
     * @param string      $folder The folder.
     *
     * @throws \Exception
     *
     * @return array ['folder' => stat, 'file' => stat of image.wim]
     */
    private static function _checkFolder(StorageNode $Node, string $folder): array
    {
        $path = $folder . '/' . self::FILE;
        $found = [];
        $types = [
            'folder' => [$folder, self::TYPE_FOLDER, _('%s is a link, or not a folder. Copy the folder itself, not a link.')],
            'file' => [$path, self::TYPE_FILE, _('%s is not a regular file. Copy the file itself, not a link.')]
        ];
        foreach ($types as $key => list($item, $type, $wrong)) {
            $stat = self::_stat($Node, $item);
            if (null === $stat) {
                // A folder that is closed to FOG hides the file in it.
                if (isset($found['folder'])
                    && in_array(self::FILE, self::_names($Node, $folder), true)
                ) {
                    throw self::_closed($Node, $folder, "no stat of $item");
                }
                throw self::_refuse(
                    sprintf(
                        _('There is no image.wim in %1$s on the storage node %2$s. Copy the file there with that name.'),
                        $folder,
                        (string)$Node->get('name')
                    )
                );
            }
            if ($type !== ($stat['mode'] & self::TYPE_MASK)) {
                throw self::_refuse(sprintf($wrong, $item));
            }
            $found[$key] = $stat;
        }
        $names = self::_names($Node, $folder);
        // The WinPE script stops on a name that the content endpoint cannot
        // send (Get-FogManifestFiles).
        foreach ($names as $name) {
            if (!preg_match(ContentEndpoint::NAME_PATTERN, $name)
                || UploadToken::PART_SUFFIX === substr($name, -strlen(UploadToken::PART_SUFFIX))
            ) {
                throw self::_refuse(
                    sprintf(
                        _('The folder has a name that a WIM deploy cannot read: %s. Move it out of the folder.'),
                        ImageVerify::shownName($name)
                    )
                );
            }
            // The manifest names the files in a subfolder too, and the script
            // stops on them. An entry that is gone by now is no problem.
            $stat = self::_stat($Node, $folder . '/' . $name);
            if (null !== $stat && self::TYPE_FILE !== ($stat['mode'] & self::TYPE_MASK)) {
                throw self::_refuse(
                    sprintf(
                        _('The folder has an entry that is not a regular file: %s. Move it out of the folder.'),
                        ImageVerify::shownName($name)
                    )
                );
            }
        }
        return $found;
    }
    /**
     * Gives the web server read access that is missing.
     *
     * @param StorageNode $Node  The node.
     * @param string      $path  The folder or the file.
     * @param array       $stat  Its stat.
     * @param int         $bits  The mode bits that must be set.
     * @param array       $modes Gets the old mode, by path, before a change.
     *
     * @throws \Exception
     *
     * @return void
     */
    private static function _openToWebServer(
        StorageNode $Node,
        string $path,
        array $stat,
        int $bits,
        array &$modes
    ): void {
        if ($bits === ($stat['mode'] & $bits)) {
            return;
        }
        $mode = $stat['mode'] & ~self::TYPE_MASK;
        $modes[$path] = $mode;
        // Before the change: a process that is killed after it puts nothing
        // back, and this line then says what the mode was.
        self::logFault(
            sprintf(
                'WIM import: storage node %s: the mode of %s changes from %o to %o',
                $Node->get('name'),
                $path,
                $mode,
                $mode | $bits
            )
        );
        self::$FOGSSH->sftp_chmod($path, $mode | $bits);
        $now = self::_stat($Node, $path);
        if (null === $now) {
            throw self::_unreadable($Node, "$path is gone");
        }
        if ($bits !== ($now['mode'] & $bits)) {
            throw self::_refuse(
                sprintf(
                    _('The web server on the storage node cannot read %s. Give read access to others (chmod o+r on the file, o+rx on the folder).'),
                    $path
                )
            );
        }
    }
    /**
     * Puts back the modes that _openToWebServer() changed.
     *
     * The session can be what failed, so one new session gets a second try.
     *
     * @param StorageNode $Node  The node.
     * @param array|null  $pool  As _connect().
     * @param int[]       $modes The old modes, by path.
     *
     * @return void
     */
    private static function _putBack(StorageNode $Node, ?array $pool, array $modes): void
    {
        for ($try = 1; $modes && $try <= 2; $try++) {
            try {
                if ($try > 1) {
                    self::$FOGSSH->disconnect();
                    self::_connect($Node, $pool);
                }
                foreach ($modes as $path => $mode) {
                    $stat = self::_stat($Node, $path);
                    // The node can have refused the change: then the old mode
                    // is still there.
                    if ($stat
                        && ($mode === ($stat['mode'] & ~self::TYPE_MASK) || self::$FOGSSH->sftp_chmod($path, $mode))
                    ) {
                        unset($modes[$path]);
                    }
                }
            } catch (\Exception $e) {
                // _unreadable() logged the cause.
                unset($e);
            }
        }
        foreach ($modes as $path => $mode) {
            self::logFault(
                sprintf(
                    'WIM import: storage node %s: the mode of %s was not put back to %o',
                    $Node->get('name'),
                    $path,
                    $mode
                )
            );
        }
    }
    /**
     * The editions of the file, when nothing changed it during the read.
     *
     * @param StorageNode $Node   The node.
     * @param string      $folder The folder.
     * @param array       $before The stat of the file before the read.
     *
     * @throws \Exception
     *
     * @return array[]
     */
    private static function _editions(StorageNode $Node, string $folder, array $before): array
    {
        $path = $folder . '/' . self::FILE;
        $editions = WimFile::parse(
            static function (int $offset, int $length) use ($Node, $path) {
                try {
                    return self::$FOGSSH->readRange($path, $offset, $length);
                } catch (\Exception $e) {
                    throw self::_closed($Node, $path, $e->getMessage());
                }
            },
            (int)$before['size']
        );
        $after = self::_stat($Node, $path);
        if (null === $after
            || (int)$before['size'] !== (int)$after['size']
            || (int)$before['mtime'] !== (int)$after['mtime']
        ) {
            throw self::_refuse(
                _('image.wim changed while FOG read it. Wait until the copy is done, then try again.')
            );
        }
        return $editions;
    }
    /**
     * The edition with this index.
     *
     * @param array[] $editions The editions of the file.
     * @param int     $index    The index.
     *
     * @throws \Exception
     *
     * @return array
     */
    public static function edition(array $editions, int $index): array
    {
        foreach ($editions as $edition) {
            if ($index !== $edition['index']) {
                continue;
            }
            if ('' !== $edition['refusal']) {
                throw self::_refuse($edition['refusal']);
            }
            return $edition;
        }
        throw new \Exception(
            sprintf(_('image.wim has no index %d.'), $index),
            HTTPResponseCodes::HTTP_BAD_REQUEST
        );
    }
    /**
     * The stat of a path, not of what a link points to.
     *
     * The answer for a missing path and for a dead session is the same false.
     * So a false asks for the image store itself, which is always there.
     *
     * @param StorageNode $Node The node.
     * @param string      $path The path.
     *
     * @throws \Exception
     *
     * @return array|null null when nothing is there
     */
    private static function _stat(StorageNode $Node, string $path): ?array
    {
        $stat = self::_ssh($Node, static function () use ($path) {
            return @self::$FOGSSH->sftp_lstat($path);
        });
        if ($stat) {
            return $stat;
        }
        $store = self::_ssh($Node, static function () use ($Node) {
            return @self::$FOGSSH->sftp_lstat(rtrim((string)$Node->get('ftppath'), '/') ?: '/');
        });
        if (!$store) {
            throw self::_unreadable($Node, "no stat of $path, nor of the image store");
        }
        return null;
    }
    /**
     * Runs one call on the SSH session. What it throws is a refusal.
     *
     * @param StorageNode $Node The node.
     * @param callable    $call The call.
     *
     * @throws \Exception
     *
     * @return mixed what the call returns
     */
    private static function _ssh(StorageNode $Node, callable $call)
    {
        try {
            return $call();
        } catch (\Exception $e) {
            throw self::_unreadable($Node, $e->getMessage());
        }
    }
    /**
     * The refusal of a node that does not answer. The cause goes to the log.
     *
     * @param StorageNode $Node The node.
     * @param string      $why  What failed.
     *
     * @return \Exception
     */
    private static function _unreadable(StorageNode $Node, string $why): \Exception
    {
        self::logFault(sprintf('WIM import: storage node %s: %s', $Node->get('name'), $why));
        return self::_refuse(
            sprintf(
                _('The storage node %s could not be read over SSH. Nothing was changed.'),
                (string)$Node->get('name')
            )
        );
    }
    /**
     * The names in the folder.
     *
     * @param StorageNode $Node   The node.
     * @param string      $folder The folder.
     *
     * @throws \Exception
     *
     * @return string[]
     */
    private static function _names(StorageNode $Node, string $folder): array
    {
        $names = self::_ssh($Node, static function () use ($folder) {
            return self::$FOGSSH->listDir($folder);
        });
        if (null === $names) {
            throw self::_closed($Node, $folder, "no list of $folder");
        }
        return $names;
    }
    /**
     * The refusal of a path that is there, and that FOG cannot open.
     *
     * A dead session fails in the same way, so the stat asks for that first.
     *
     * @param StorageNode $Node The node.
     * @param string      $path The path.
     * @param string      $why  What failed.
     *
     * @throws \Exception when the node does not answer
     *
     * @return \Exception
     */
    private static function _closed(StorageNode $Node, string $path, string $why): \Exception
    {
        if (null === self::_stat($Node, $path)) {
            return self::_unreadable($Node, $why);
        }
        self::logFault(sprintf('WIM import: storage node %s: %s', $Node->get('name'), $why));
        return self::_refuse(
            sprintf(
                _('FOG cannot open %1$s on the storage node %2$s. Give the FOG user of that node read access to it.'),
                $path,
                (string)$Node->get('name')
            )
        );
    }
    /**
     * The refusal of an image that another writer has. The writer can be in
     * another folder: a remote pull into another storage group.
     *
     * @param Image $Image The image.
     *
     * @return \Exception
     */
    private static function _busy(Image $Image): \Exception
    {
        return self::_refuse(
            sprintf(
                _('A capture, a WIM import or a remote pull is changing the files of the image %s. Try again.'),
                (string)$Image->get('name')
            )
        );
    }
    /**
     * The refusal of an image whose path, node or generation changed after
     * the import read it. No writer has to be active: an edit does it too.
     *
     * @param Image $Image The image.
     *
     * @return \Exception
     */
    private static function _changed(Image $Image): \Exception
    {
        return self::_refuse(
            sprintf(
                _('The image %s changed during the import. Nothing was imported. Try again.'),
                (string)$Image->get('name')
            )
        );
    }
    /**
     * A refusal: the image, the node or the file is not ready.
     *
     * @param string $text The text for the admin.
     *
     * @return \Exception
     */
    private static function _refuse(string $text): \Exception
    {
        return new \Exception($text, HTTPResponseCodes::HTTP_CONFLICT);
    }
}
