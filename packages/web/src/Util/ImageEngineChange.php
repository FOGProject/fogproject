<?php
/**
 * Changes the imaging engine of an image that has no data (#3690).
 *
 * PHP version 7.4+
 *
 * @category ImageEngineChange
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\BootPin;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Managers\RemoteImageManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\ImageVerify;

/**
 * Switches an image between Partclone and WIM.
 *
 * The files of one engine are of no use to the other one. So the switch is
 * for an image that has no files: every storage node that FOG uses is asked,
 * and a node that cannot be asked refuses. After it, the image waits for data
 * (ImagingEngine::DATA_AWAITING), and FOG deploys it again only after a
 * capture, a WIM import or a remote pull.
 *
 * preview() changes nothing and gives a token. change() makes every check
 * again under the locks of a capture, and refuses another token: the image or
 * a node is then not what the admin saw.
 *
 * A refusal is an \Exception with code 404, 409 or 400 and a text for the
 * admin, as in WimImport. The caller checks the permission and the object
 * scope of the image. This class names a storage node or a schedule only to a
 * user who may see it, and never another image, a host or a session.
 *
 * @category ImageEngineChange
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageEngineChange extends FOGBase
{
    /**
     * What the log names this work.
     *
     * @var string
     */
    const LABEL = 'Imaging engine change';
    /**
     * The file that shows that the disk of an image store is mounted.
     *
     * @var string
     */
    const MOUNT_CHECK = '.mntcheck';

    /**
     * Tells if the engine can change, and everything that stops it.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array ['from', 'to', 'name', 'allowed', 'token' (for change(),
     *               '' when it is not allowed), 'refusals' (each 'code' and
     *               'text'), 'warnings', 'schedules' (names), 'notChecked'
     *               (names of the disabled nodes that were not asked)]
     */
    public static function preview(int $imageID): array
    {
        return WimImport::guard(static function () use ($imageID) {
            return self::_preview(self::_image($imageID));
        }, self::LABEL);
    }
    /**
     * Changes the engine, and sets what belongs to the old one to its
     * default.
     *
     * @param int    $imageID The image.
     * @param string $engine  The new engine.
     * @param string $token   The 'token' of preview().
     *
     * @throws \Exception
     *
     * @return array ['engine', 'from', 'generation']
     */
    public static function change(int $imageID, string $engine, string $token): array
    {
        return WimImport::guard(static function () use ($imageID, $engine, $token) {
            ImagingEngine::assertValue($engine);
            if ('' === $token) {
                throw new \Exception(_('Open the preview first.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
            }
            $Image = self::_image($imageID);
            if ($engine === $Image->get('engine')) {
                throw self::_refuse(_('This image already uses this imaging engine. Reload the page.'));
            }
            $nodes = self::_survey($Image)['nodes'];
            if ([] === $nodes) {
                throw self::_refuse(self::_noNodeText());
            }
            $first = reset($nodes);
            // The locks of a capture, a pull and a WIM import. With a wrong
            // path there is no folder, and the preview below says so.
            $free = StorageNode::lockImageFiles(
                $imageID,
                (string)$first['node']->get('ip'),
                ImageVerify::imageFolder($first['places'][0], $Image->get('path')) ?? $first['places'][0],
                WimImport::LOCK_WAIT
            );
            if (null === $free) {
                throw self::_refuse(_('Another process writes the files of this image. Try again.'));
            }
            try {
                // A process that had the lock can have changed the image.
                $Image = self::_image($imageID);
                $preview = self::_preview($Image);
                if (!$preview['allowed']) {
                    throw self::_refuseAll($preview['refusals']);
                }
                if (!hash_equals($preview['token'], $token)) {
                    throw self::_changed();
                }
                return self::_store($Image, $engine, $token);
            } finally {
                $free();
            }
        }, self::LABEL);
    }
    /**
     * The audit row of a change, one shape for each caller.
     *
     * @param int    $imageID The image.
     * @param string $name    The name of the image.
     * @param string $from    The old engine.
     * @param string $to      The new engine.
     *
     * @return array
     */
    public static function auditRow(int $imageID, string $name, string $from, string $to): array
    {
        return [
            'type' => Audit::IMAGE_ENGINE_CHANGED,
            'subjectType' => 'image',
            'subjectID' => $imageID,
            'subjectLabel' => $name,
            'permission' => 'image.edit',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('%s to %s', $from, $to)
        ];
    }
    /**
     * The image, when it has an engine that can change.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return Image
     */
    private static function _image(int $imageID): Image
    {
        $Image = WimImport::stored($imageID);
        if (!in_array($Image->get('engine'), [ImagingEngine::PARTCLONE, ImagingEngine::WIM], true)) {
            throw self::_refuse(_('Unknown imaging engine.'));
        }
        return $Image;
    }
    /**
     * The body of preview().
     *
     * @param Image $Image The image.
     *
     * @return array as preview()
     */
    private static function _preview(Image $Image): array
    {
        $to = self::_other($Image);
        $survey = self::_survey($Image);
        $refusals = self::_databaseRefusals($Image);
        // With no folder to look for, there is nothing to ask a node.
        if (null !== ImageVerify::imageFolder('/x', $Image->get('path'))) {
            $refusals = array_merge($refusals, self::_nodeRefusals($Image, $survey['nodes']));
        }
        $notChecked = [];
        foreach ($survey['skipped'] as $nodeID => $name) {
            $notChecked[] = self::_mayNameNode($nodeID) ? $name : _('a storage node that you cannot see');
        }
        return [
            'from' => (string)$Image->get('engine'),
            'to' => $to,
            'name' => (string)$Image->get('name'),
            'allowed' => [] === $refusals,
            'token' => [] === $refusals ? self::_token($Image, $survey) : '',
            'refusals' => $refusals,
            'warnings' => self::_warnings($Image, $to),
            'schedules' => ImagingEngine::WIM === $to ? self::_schedules((int)$Image->get('id')) : [],
            'notChecked' => array_values(array_unique($notChecked))
        ];
    }
    /**
     * The engine that the image does not have.
     *
     * @param Image $Image The image.
     *
     * @return string
     */
    private static function _other(Image $Image): string
    {
        return ImagingEngine::WIM === $Image->get('engine') ? ImagingEngine::PARTCLONE : ImagingEngine::WIM;
    }
    /**
     * Names what the admin saw. Anything else at change() is refused.
     *
     * @param Image $Image  The image.
     * @param array $survey The answer of _survey().
     *
     * @return string
     */
    private static function _token(Image $Image, array $survey): string
    {
        $places = $survey['keys'];
        $skipped = array_keys($survey['skipped']);
        sort($places, SORT_STRING);
        sort($skipped);
        return hash(
            'sha256',
            (string)json_encode(
                [
                    (int)$Image->get('id'),
                    (string)$Image->get('engine'),
                    self::_other($Image),
                    (string)$Image->get('path'),
                    (int)$Image->get('generation'),
                    (int)$Image->get('dataState'),
                    $places,
                    $skipped
                ],
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * What stops the change, as far as the database knows.
     *
     * @param Image $Image The image.
     * @param bool  $hold  as Image::hasActiveTask()
     *
     * @return array[] each 'code' and 'text'
     */
    private static function _databaseRefusals(Image $Image, bool $hold = false): array
    {
        $imageID = (int)$Image->get('id');
        $path = (string)$Image->get('path');
        $generations = (new ImageArchiveManager())->forImage($imageID);
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        $refusals = [];
        $add = static function (bool $refused, string $code, string $text) use (&$refusals): void {
            if ($refused) {
                $refusals[] = ['code' => $code, 'text' => $text];
            }
        };
        $add(
            WimEdition::isEdition($Image),
            'edition',
            _('This image uses the WIM file of another image, so it has the engine of that image.')
        );
        $add(
            [] !== WimEdition::editionsOf($Image),
            'editions',
            _('Other images use the WIM file of this image. Delete those images first.')
        );
        $add(
            (bool)$Image->get('protected'),
            'protected',
            _('This image is protected. Turn off Image Protected first.')
        );
        // A state that this version does not know: '' for the two it knows.
        $state = ImagingEngine::dataRefusal($Image, true);
        $add('' !== $state, 'state', $state);
        foreach ($generations as $generation) {
            $add(
                $generation['protected'],
                'generation_protected',
                sprintf(_('Generation %d is protected. Remove the protection first.'), $generation['generation'])
            );
        }
        $add(
            [] !== $generations,
            'generations',
            _('This image has archived generations. Delete them on the Generations tab first.')
        );
        $add(
            [] !== self::_rows(
                'SELECT 1 FROM `imageRestore` WHERE (`irSourceImageID` = ? OR `irNewImageID` = ?)'
                . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . ') LIMIT 1',
                [$imageID, $imageID]
            ),
            'restore',
            _('A generation is being restored. Wait until it is done.')
        );
        $add(
            $Image->hasActiveTask($hold),
            'task',
            _('This image has an active task. Wait for it or cancel it.')
        );
        $add(
            [] !== self::_rows(
                'SELECT 1 FROM `multicastSessions` WHERE `msImage` = ? AND `msState` IN ('
                . implode(',', array_fill(0, count($states), '?')) . ') LIMIT 1',
                array_merge([$imageID], $states)
            ),
            'multicast',
            _('A multicast session uses this image. Wait for it or cancel it.')
        );
        $add(
            ImageSource::isLanding($imageID),
            'landing',
            _('A capture of this image is still landing. Try again when it is done.')
        );
        $add(
            null !== (new RemoteImageManager())->linkOf($imageID),
            'remote',
            _('This image is pulled from another FOG server. Remove the link first.')
        );
        $add(
            [] !== self::_rows(
                'SELECT 1 FROM `imageOnNode` WHERE `ionImageID` = ? AND `ionMoving` = 1 LIMIT 1',
                [$imageID]
            ),
            'moving',
            _('This image is being moved on a storage node. Try again when it is done.')
        );
        $add(
            null === ImageVerify::imageFolder('/x', $path),
            'path',
            _('The path of this image is not a folder inside the image store. Correct the path first.')
        );
        $add(
            Image::pathInUse($path, $imageID) || [] !== Image::foldersInside($path, $imageID),
            'folder',
            _('Another image uses the folder of this image, or a folder inside it. Give each image a folder of its own.')
        );
        return $refusals;
    }
    /**
     * The storage nodes to ask, and the ones to leave alone.
     *
     * Every row is read, in each storage group, with a plain statement: a
     * scope of the user would hide a node that has data. A disabled node is
     * not asked, because it can be a retired one that never answers. But when
     * a storage group of the image has no other node, FOG still deploys from
     * its disabled nodes (StorageGroup::deployNodeIDs()), so those are asked.
     *
     * @param Image $Image The image.
     *
     * @return array ['nodes' => node ID => ['node', 'enabled', 'places'],
     *               'keys' => string[], 'skipped' => node ID => name]
     */
    private static function _survey(Image $Image): array
    {
        $groups = self::_rows(
            'SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = ?',
            [(int)$Image->get('id')]
        ) ?: self::_rows('SELECT MIN(`ngID`) FROM `nfsGroups`');
        $groups = array_map('intval', array_column($groups, 0));
        $rows = self::_rows(
            'SELECT `ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmMaxClients`'
            . ' FROM `nfsGroupMembers` ORDER BY `ngmID`'
        );
        // The groups with a node that StorageGroup::loadEnablednodes() takes.
        $served = [];
        foreach ($rows as list(, , $groupID, $enabled, $clients)) {
            if (1 === (int)$enabled && (int)$clients > 0) {
                $served[] = (int)$groupID;
            }
        }
        $survey = ['nodes' => [], 'keys' => [], 'skipped' => []];
        foreach ($rows as list($nodeID, $name, $groupID, $enabled)) {
            $nodeID = (int)$nodeID;
            $enabled = 1 === (int)$enabled;
            $inUse = in_array((int)$groupID, $groups, true) && !in_array((int)$groupID, $served, true);
            if (!$enabled && !$inUse) {
                $survey['skipped'][$nodeID] = (string)$name;
                continue;
            }
            $Node = new StorageNode($nodeID);
            $address = strtolower(trim((string)$Node->get('ip')));
            foreach (array_merge(
                [(string)$Node->get('ftppath')],
                StoragePaths::ftpPathsForNodes([$nodeID])
            ) as $path) {
                $place = '' === trim($path) ? '' : (rtrim($path, '/') ?: '/');
                // A node with no address is no place that another one has.
                $key = implode('|', ['' === $address ? 'node ' . $nodeID : $address, $Node->sshPort(), $place]);
                if (in_array($key, $survey['keys'], true)) {
                    continue;
                }
                $survey['keys'][] = $key;
                $survey['nodes'][$nodeID] = $survey['nodes'][$nodeID]
                    ?? ['node' => $Node, 'enabled' => $enabled, 'places' => []];
                $survey['nodes'][$nodeID]['places'][] = $place;
            }
        }
        return $survey;
    }
    /**
     * What stops the change on the storage nodes.
     *
     * @param Image $Image The image.
     * @param array $nodes The 'nodes' of _survey().
     *
     * @return array[] each 'code' and 'text'
     */
    private static function _nodeRefusals(Image $Image, array $nodes): array
    {
        if ([] === $nodes) {
            return [['code' => 'no_node', 'text' => self::_noNodeText()]];
        }
        $refusals = [];
        foreach ($nodes as $nodeID => $asked) {
            $named = self::_mayNameNode($nodeID);
            foreach (self::_askNode($Image, $asked) as $refusal) {
                if (!$named) {
                    $refusal['text'] = 'data' === $refusal['code']
                        ? _('This image has data on a storage node that you cannot see. Ask an administrator.')
                        : _('FOG cannot check a storage node that you cannot see. Ask an administrator.');
                }
                if (!in_array($refusal, $refusals, true)) {
                    $refusals[] = $refusal;
                }
            }
        }
        return $refusals;
    }
    /**
     * Asks one storage node for data of the image.
     *
     * What cannot be read is a refusal, never "no data".
     *
     * @param Image $Image The image.
     * @param array $asked One row of the 'nodes' of _survey().
     *
     * @return array[] each 'code' and 'text', [] when the node has no data
     */
    private static function _askNode(Image $Image, array $asked): array
    {
        $Node = $asked['node'];
        $name = (string)$Node->get('name');
        $silent = [
            'code' => 'unknown',
            'text' => sprintf(
                $asked['enabled']
                    ? _('FOG cannot connect to the storage node %s, so it cannot check it for data. Start the node, or disable it in FOG if it is retired.')
                    : _('FOG cannot connect to the storage node %s, so it cannot check it for data. The node is disabled, but its storage group has no other node to use. Start the node, or enable another node in that group.'),
                $name
            )
        ];
        try {
            if ('' === trim((string)$Node->get('ip')) || '' === trim((string)$Node->get('user'))) {
                self::_log($name, 'it has no address or no user');
                return [$silent];
            }
            if (!self::_answers($Node)) {
                self::_log($name, 'the SSH port does not answer');
                return [$silent];
            }
            if (!$Node->sftpConnect(self::$FOGSSH)) {
                self::_log($name, 'SSH or SFTP failed at: ' . self::$FOGSSH->lastFailure());
                return [$silent];
            }
            $refusals = [];
            foreach ($asked['places'] as $place) {
                $refusals = array_merge($refusals, self::_askPlace($Image, $name, $place));
            }
            return $refusals;
        } catch (\Throwable $e) {
            // \Error too: an ssh2 call on a session that is gone is one.
            self::_log($name, self::shortName($e) . ': ' . $e->getMessage());
            return [$silent];
        } finally {
            try {
                self::$FOGSSH->disconnect();
            } catch (\Throwable $e) {
                // The session is gone already.
                unset($e);
            }
        }
    }
    /**
     * Does the SSH port of a node answer?
     *
     * Not the web port, as StorageNode::loadOnline() asks too: the files are
     * read over SSH. A node at an address of this server needs no question,
     * by the same rule as there.
     *
     * @param StorageNode $Node The node.
     *
     * @return bool
     */
    private static function _answers(StorageNode $Node): bool
    {
        $address = (string)$Node->get('ip');
        if (count(self::$ips ?: []) > 0
            && in_array(self::resolveHostname($address), self::$ips, true)
        ) {
            return true;
        }
        // One answer for each address, in an array: [false] is not false.
        $answers = self::$FOGURLRequests->isAvailable($address, 1, $Node->sshPort());
        return (bool)($answers[0] ?? false);
    }
    /**
     * Looks for data of the image in one image store of a connected node.
     *
     * @param Image  $Image The image.
     * @param string $name  The name of the node.
     * @param string $place The image store.
     *
     * @return array[] each 'code' and 'text'
     */
    private static function _askPlace(Image $Image, string $name, string $place): array
    {
        $folder = (string)ImageVerify::imageFolder($place, $Image->get('path'));
        $unreadable = static function (string $what) use ($name): array {
            self::_log($name, "$what could not be read");
            return [
                'code' => 'unknown',
                'text' => sprintf(_('FOG cannot read %1$s on the storage node %2$s. Check its permissions.'), $what, $name)
            ];
        };
        // $folder would name a path that nobody set.
        if ('' === $place) {
            self::_log($name, 'it has no FTP path');
            return [[
                'code' => 'unknown',
                'text' => sprintf(
                    _('The storage node %s has no FTP path, so FOG cannot check it for data. Set its FTP path first.'),
                    $name
                )
            ]];
        }
        // On an unmounted disk every image looks deleted.
        $mounted = @self::$FOGSSH->sftp_lstat(rtrim($place, '/') . '/' . self::MOUNT_CHECK);
        if (!$mounted || WimImport::TYPE_FILE !== ($mounted['mode'] & WimImport::TYPE_MASK)) {
            self::_log($name, "$place has no " . self::MOUNT_CHECK);
            return [[
                'code' => 'unknown',
                'text' => sprintf(
                    _('The folder %1$s on the storage node %2$s has no .mntcheck file. Mount the disk. If it is mounted, create that empty file.'),
                    $place,
                    $name
                )
            ]];
        }
        $data = static function (string $what) use ($name): array {
            return [
                'code' => 'data',
                'text' => sprintf(
                    _('This image has data: %1$s on the storage node %2$s. FOG does not delete it. Capture into a new image with the other engine instead.'),
                    $what,
                    $name
                )
            ];
        };
        $refusals = [];
        $stat = @self::$FOGSSH->sftp_lstat($folder);
        if (!$stat) {
            if (!self::$FOGSSH->isGone($folder)) {
                $refusals[] = $unreadable($folder);
            }
        } elseif (WimImport::TYPE_FOLDER !== ($stat['mode'] & WimImport::TYPE_MASK)) {
            $refusals[] = $data($folder);
        } else {
            $files = self::$FOGSSH->listDir($folder);
            if (null === $files) {
                $refusals[] = $unreadable($folder);
            } elseif ([] !== $files) {
                $refusals[] = $data($folder);
            }
        }
        // A capture can have kept an older copy beside the folder (#3494). A
        // copy that names no image goes to the next image with this path.
        $slash = (int)strrpos($folder, '/');
        $parent = substr($folder, 0, $slash) ?: '/';
        if (self::$FOGSSH->isGone($parent)) {
            return $refusals;
        }
        $names = self::$FOGSSH->listDir($parent);
        if (null === $names) {
            $refusals[] = $unreadable($parent);
            return $refusals;
        }
        foreach ($names as $file) {
            $kept = Image::keptName($file, substr($folder, $slash + 1));
            if (null !== $kept && in_array($kept['image'], [0, (int)$Image->get('id')], true)) {
                $refusals[] = $data(rtrim($parent, '/') . '/' . $file);
            }
        }
        return $refusals;
    }
    /**
     * What the admin must know before the change. It refuses nothing.
     *
     * @param Image  $Image The image.
     * @param string $to    The new engine.
     *
     * @return string[]
     */
    private static function _warnings(Image $Image, string $to): array
    {
        if (ImagingEngine::WIM !== $to) {
            return [
                sprintf(
                    _('Image Type: %1$s. Image Partition: %2$s. Check them before the capture.'),
                    (string)$Image->getImageType()->get('name'),
                    (string)$Image->getImagePartitionType()->get('name')
                )
            ];
        }
        $warnings = [
            _('A WIM image needs HTTPS: turn on "Serve images over HTTPS" on its storage nodes, and "Accept captures over HTTPS" on the node that takes the capture.')
        ];
        // A read that failed is not READY, so it warns too. The text is true
        // for both.
        if (WimReadiness::READY !== WimReadiness::media()['state']) {
            $warnings[] = _('A WIM image needs WinPE boot media, and FOG found no complete one that is set to "Use for WIM imaging". Turn on that setting for one on the WinPE Boot Media page.');
        }
        return $warnings;
    }
    /**
     * The active schedules of the image that a WIM image cannot run
     * (ImagingEngine::taskRefusal()), when the user may see them.
     *
     * @param int $imageID The image.
     *
     * @return string[] their names
     */
    private static function _schedules(int $imageID): array
    {
        if (!Authorization::can('task.view')) {
            return [];
        }
        $names = [];
        foreach (Route::getList('scheduledtask', ['isActive' => 1]) as $schedule) {
            $typeID = (int)$schedule->taskTypeID;
            $Type = new TaskType($typeID);
            if (!$Type->isMulticast()
                && (!$Type->isImagingTask()
                || in_array($typeID, ImagingEngine::WIM_TASKS, true))
            ) {
                continue;
            }
            $group = (bool)$schedule->isGroupTask;
            $targetID = (int)$schedule->hostID;
            // As ScheduledTask::save(): a group deploy has its own image, or
            // else the image of each host.
            $chosenID = $group && $Type->isDeploy() ? (int)$schedule->imageID : 0;
            $uses = $chosenID > 0
                ? $imageID === $chosenID
                : [] !== self::_rows(
                    $group
                        ? 'SELECT 1 FROM `hosts` INNER JOIN `groupMembers` ON `gmHostID` = `hostID`'
                            . ' WHERE `gmGroupID` = ? AND `hostImage` = ? LIMIT 1'
                        : 'SELECT 1 FROM `hosts` WHERE `hostID` = ? AND `hostImage` = ? LIMIT 1',
                    [$targetID, $imageID]
                );
            if ($uses && Authorization::objectInScope($group ? 'group' : 'host', $targetID)) {
                $names[] = (string)$schedule->name;
            }
        }
        return $names;
    }
    /**
     * Stores the new engine. One failure rolls all of it back.
     *
     * @param Image  $Image  The image, as the checks read it.
     * @param string $engine The new engine.
     * @param string $token  The token of those checks.
     *
     * @throws \Throwable
     *
     * @return array as change()
     */
    private static function _store(Image $Image, string $engine, string $token): array
    {
        return self::$DB->transaction(static function () use ($Image, $engine, $token) {
            $imageID = (int)$Image->get('id');
            $generation = (int)$Image->get('generation') + 1;
            // An edit of the image and a new task take no folder lock. Both
            // wait for this row from here on, and the reads below are later
            // than the lock.
            $stored = self::_rows(
                'SELECT `imageEngine`, `imagePath`, `imageGeneration`, `imageDataState`, `imageProtect`,'
                . ' `imageWimSourceID` FROM `images` WHERE `imageID` = ? FOR UPDATE',
                [$imageID]
            );
            $checked = array_map(static function (string $field) use ($Image): string {
                return (string)$Image->get($field);
            }, ['engine', 'path', 'generation', 'dataState', 'protected', 'wimSourceID']);
            if ([] === $stored || $checked !== array_map('strval', $stored[0])) {
                throw self::_changed();
            }
            $refusals = self::_databaseRefusals($Image, true);
            if ([] !== $refusals) {
                throw self::_refuseAll($refusals);
            }
            // A node that was enabled since the checks was not asked.
            if (!hash_equals(self::_token($Image, self::_survey($Image)), $token)) {
                throw self::_changed();
            }
            // Not through Image::save(), which refuses another engine for
            // every other writer. The save after it sends the webhook event.
            self::_run(
                'UPDATE `images` SET `imageEngine` = ?, `imageCaptureSettings` = NULL WHERE `imageID` = ?',
                [$engine, $imageID]
            );
            $New = new Image($imageID);
            foreach (self::_defaults($generation) as $field => $value) {
                $New->set($field, $value);
            }
            if (!$New->save()) {
                throw new \RuntimeException('the image was not saved');
            }
            self::_run(
                'UPDATE `imageGroupAssoc` SET `igaNewest` = 0, `igaNewestSince` = NULL WHERE `igaImageID` = ?',
                [$imageID]
            );
            (new ImageManifestFileManager())->purgeOlder($imageID, $generation);
            self::_run('DELETE FROM `contentTransfers` WHERE `ctImageID` = ?', [$imageID]);
            BootPin::revokeForImages([$imageID], 'imaging engine changed');
            // revoke() answers false for a write that failed.
            if ([] !== self::_rows(
                'SELECT 1 FROM `bootPins` WHERE `bpScope` = ? AND `bpTargetID` = ? AND `bpRevoked` = 0 LIMIT 1',
                [BootPin::SCOPE_IMAGE, $imageID]
            )) {
                throw new \RuntimeException('a boot PIN of the image was not revoked');
            }
            return [
                'engine' => $engine,
                'from' => (string)$Image->get('engine'),
                'generation' => $generation
            ];
        });
    }
    /**
     * The fields that belong to the files or to the engine, as a new image
     * has them.
     *
     * @param int $generation The new generation.
     *
     * @return array
     */
    private static function _defaults(int $generation): array
    {
        return [
            'dataState' => ImagingEngine::DATA_AWAITING,
            'generation' => $generation,
            'format' => self::_setting('FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT', Image::FORMAT_MIN, Image::FORMAT_MAX, 5),
            'compress' => self::_setting('FOG_PIGZ_COMP', 0, 22, 6),
            'cleanBootEntries' => 0,
            'wimCompress' => ImagingEngine::WIM_COMPRESS_DEFAULT,
            'wimRecovery' => 0,
            'wimFastStartupOff' => 0,
            'wimIndex' => 1,
            'wimAppliedBytes' => 0,
            'size' => '',
            'srvsize' => 0,
            'archID' => null,
            'sectorsize' => null
        ];
    }
    /**
     * A setting that is a whole number in a range.
     *
     * @param string $key     The setting.
     * @param int    $min     The lowest value.
     * @param int    $max     The highest value.
     * @param int    $default The value for any other content.
     *
     * @return int
     */
    private static function _setting(string $key, int $min, int $max, int $default): int
    {
        return (int)filter_var(
            self::getSetting($key),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max, 'default' => $default]]
        );
    }
    /**
     * May the user see this storage node, and so its name and its folders?
     *
     * @param int $nodeID The node.
     *
     * @return bool
     */
    private static function _mayNameNode(int $nodeID): bool
    {
        return Authorization::can('storagenode.view') && Authorization::objectInScope('storagenode', $nodeID);
    }
    /**
     * Runs one statement.
     *
     * @param string $sql   The statement.
     * @param array  $binds Its values, in order.
     *
     * @return \PDOStatement
     */
    private static function _run(string $sql, array $binds = []): \PDOStatement
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($binds);
        return $statement;
    }
    /**
     * Every row of one plain read, no scope.
     *
     * @param string $sql   The statement.
     * @param array  $binds Its values, in order.
     *
     * @return array[] each a list of the columns
     */
    private static function _rows(string $sql, array $binds = []): array
    {
        return self::_run($sql, $binds)->fetchAll(\PDO::FETCH_NUM);
    }
    /**
     * Logs why a storage node could not be asked. The admin sees no detail.
     *
     * @param string $name The name of the node.
     * @param string $why  What failed.
     *
     * @return void
     */
    private static function _log(string $name, string $why): void
    {
        self::logFault(sprintf('%s: storage node %s: %s', self::LABEL, $name, $why));
    }
    /**
     * The text for a server with no storage node to ask.
     *
     * @return string
     */
    private static function _noNodeText(): string
    {
        return _('FOG found no enabled storage node to check.');
    }
    /**
     * The refusal of a token that is not of the current state.
     *
     * @return \Exception
     */
    private static function _changed(): \Exception
    {
        return self::_refuse(_('The image or a storage node changed after the preview. Open the preview again.'));
    }
    /**
     * One refusal with every reason.
     *
     * @param array[] $refusals each 'code' and 'text'
     *
     * @return \Exception
     */
    private static function _refuseAll(array $refusals): \Exception
    {
        return self::_refuse(implode(' ', array_column($refusals, 'text')));
    }
    /**
     * A refusal: the image or a storage node does not allow the change.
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
