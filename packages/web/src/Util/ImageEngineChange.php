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
use FOG\Exception\StoreUnread;
use FOG\Items\BootPin;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\StorageNode;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Managers\RemoteImageManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\FileDeleter;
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
 * An image that has files needs ImageEngineJob (#3643): it deletes them, and
 * then changes the engine. It asks the same questions here, so the rules are
 * in one place. The methods with @internal are public only for that class.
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
     * Tells if the engine can change, and everything that stops it.
     *
     * @param int  $imageID  The image.
     * @param bool $withData True to ask for ImageEngineJob::request(): files
     *                       and archived generations then do not refuse, and
     *                       the answer names what the job deletes.
     *
     * @throws \Exception
     *
     * @return array ['from', 'to', 'name', 'allowed', 'token' (for change(),
     *               '' when it is not allowed), 'refusals' (each 'code' and
     *               'text'), 'warnings', 'schedules' (names), 'notChecked'
     *               (names of the disabled nodes that were not asked)].
     *               With $withData also 'hasData' (bool), 'willDelete' (each
     *               'node', 'folder' and 'outside', true for a node in no
     *               storage group of the image) and 'generations' (numbers)
     */
    public static function preview(int $imageID, bool $withData = false): array
    {
        return WimImport::guard(static function () use ($imageID, $withData) {
            return self::look(self::_image($imageID), $withData)['preview'];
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
            return self::locked($imageID, $engine, $token, static function (Image $Image) use ($engine, $token) {
                $preview = self::look($Image, false)['preview'];
                if (!$preview['allowed']) {
                    throw self::refuseAll($preview['refusals']);
                }
                if (!hash_equals($preview['token'], $token)) {
                    throw self::changed();
                }
                return self::_store($Image, $engine, $token);
            });
        }, self::LABEL);
    }
    /**
     * Checks what the admin posted, and runs the work under the locks of a
     * capture, a pull and a WIM import.
     *
     * @param int      $imageID The image.
     * @param string   $engine  The new engine.
     * @param string   $token   The 'token' of preview(). The work compares it.
     * @param callable $work    Gets the image, loaded under the locks.
     *
     * @throws \Exception
     *
     * @internal
     *
     * @return mixed what the work returns
     */
    public static function locked(int $imageID, string $engine, string $token, callable $work)
    {
        ImagingEngine::assertValue($engine);
        if ('' === $token) {
            throw new \Exception(_('Open the preview first.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        $Image = self::_image($imageID);
        if ($engine === $Image->get('engine')) {
            throw self::refuse(_('This image already uses this imaging engine. Reload the page.'));
        }
        $nodes = self::survey($Image)['nodes'];
        if ([] === $nodes) {
            throw self::refuse(self::_noNodeText());
        }
        $first = reset($nodes);
        $store = reset($first['places']);
        // With a wrong path there is no folder, and the preview of the work
        // says so.
        $free = StorageNode::lockImageFiles(
            $imageID,
            (string)$first['node']->get('ip'),
            ImageVerify::imageFolder($store, $Image->get('path')) ?? $store,
            WimImport::LOCK_WAIT
        );
        if (null === $free) {
            throw self::refuse(_('Another process writes the files of this image. Try again.'));
        }
        try {
            // A process that had the lock can have changed the image.
            return $work(self::_image($imageID));
        } finally {
            $free();
        }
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
            throw self::refuse(_('Unknown imaging engine.'));
        }
        return $Image;
    }
    /**
     * The body of preview(), and what it found.
     *
     * @param Image $Image    The image.
     * @param bool  $withData as preview()
     *
     * @internal
     *
     * @return array ['preview' => as preview(), 'folders' => the key of each
     *               place of survey() with data that a job may delete => the
     *               full paths of that data, [] without $withData]
     */
    public static function look(Image $Image, bool $withData): array
    {
        $to = self::other((string)$Image->get('engine'));
        $survey = self::survey($Image);
        $refusals = self::databaseRefusals($Image, false, $withData ? 'request' : 'empty');
        $data = [];
        // With no folder to look for, there is nothing to ask a node.
        if (null !== ImageVerify::imageFolder('/x', $Image->get('path'))) {
            $refusals = array_merge($refusals, self::_nodeRefusals($Image, $survey['nodes'], $withData, $data));
        }
        $generations = $withData ? (new ImageArchiveManager())->forImage((int)$Image->get('id')) : [];
        $hasData = [] !== $data || [] !== $generations;
        if ($hasData) {
            $refusals = array_merge($refusals, self::_deleteRefusals($Image, $survey, $data, $generations));
        }
        $notChecked = [];
        foreach ($survey['skipped'] as $nodeID => $name) {
            $notChecked[] = self::mayNameNode($nodeID) ? $name : _('a storage node that you cannot see');
        }
        $folders = [];
        foreach ($data as $found) {
            $folders[$found['key']][] = $found['folder'];
        }
        $preview = [
            'from' => (string)$Image->get('engine'),
            'to' => $to,
            'name' => (string)$Image->get('name'),
            'allowed' => [] === $refusals,
            'token' => [] === $refusals ? self::token($Image, $survey, $folders, $generations) : '',
            'refusals' => $refusals,
            'warnings' => self::_warnings($Image, $to),
            'schedules' => ImagingEngine::WIM === $to ? self::_schedules((int)$Image->get('id')) : [],
            'notChecked' => array_values(array_unique($notChecked))
        ];
        if ($withData) {
            $preview['hasData'] = $hasData;
            $preview['willDelete'] = array_map(static function (array $found) use ($survey): array {
                $asked = $survey['nodes'][$found['nodeID']];
                return [
                    'node' => (string)$asked['node']->get('name'),
                    'folder' => $found['folder'],
                    'outside' => $asked['outside']
                ];
            }, $data);
            $preview['generations'] = array_values(array_unique(array_column($generations, 'generation')));
        }
        return ['preview' => $preview, 'folders' => $folders];
    }
    /**
     * The engine that an image does not have.
     *
     * @param string $engine The engine that it has.
     *
     * @internal
     *
     * @return string
     */
    public static function other(string $engine): string
    {
        return ImagingEngine::WIM === $engine ? ImagingEngine::PARTCLONE : ImagingEngine::WIM;
    }
    /**
     * Names what the admin saw. Anything else at change() is refused.
     *
     * @param Image   $Image       The image.
     * @param array   $survey      The answer of survey().
     * @param array[] $folders     The 'folders' of look(). A place is not
     *                             enough: the admin confirms each folder.
     * @param array[] $generations The archived generations, as
     *                             ImageArchiveManager::forImage(). An image
     *                             with neither has the token of change().
     *
     * @internal
     *
     * @return string
     */
    public static function token(Image $Image, array $survey, array $folders = [], array $generations = []): string
    {
        $places = $survey['keys'];
        $skipped = array_keys($survey['skipped']);
        sort($places, SORT_STRING);
        sort($skipped);
        $seen = [
            (int)$Image->get('id'),
            (string)$Image->get('engine'),
            self::other((string)$Image->get('engine')),
            (string)$Image->get('path'),
            (int)$Image->get('generation'),
            (int)$Image->get('dataState'),
            $places,
            $skipped
        ];
        if ([] !== $folders || [] !== $generations) {
            ksort($folders, SORT_STRING);
            foreach ($folders as &$inPlace) {
                sort($inPlace, SORT_STRING);
            }
            unset($inPlace);
            $archives = array_column($generations, 'generation', 'id');
            ksort($archives);
            $seen[] = $folders;
            $seen[] = $archives;
        }
        return hash('sha256', (string)json_encode($seen, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    /**
     * What stops the change, as far as the database knows.
     *
     * @param Image  $Image The image.
     * @param bool   $hold  as Image::hasActiveTask()
     * @param string $mode  'empty' for an image that must have no data. A
     *                      job deletes the archived generations, so 'request'
     *                      leaves out that refusal. 'job' leaves out the one
     *                      for the data state too, which is that of the job.
     *                      'move' keeps the file-use checks but permits
     *                      protected images, archives, WIM sources and links.
     *
     * @internal
     *
     * @return array[] each 'code' and 'text'
     */
    public static function databaseRefusals(Image $Image, bool $hold = false, string $mode = 'empty'): array
    {
        $imageID = (int)$Image->get('id');
        $path = (string)$Image->get('path');
        $move = 'move' === $mode;
        $generations = $move ? [] : (new ImageArchiveManager())->forImage($imageID);
        $editions = WimEdition::editionsOf($Image);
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
            $move ? _('This edition uses the WIM file of another image. Move that image instead.')
                : _('This image uses the WIM file of another image, so it has the engine of that image.')
        );
        $add(
            !$move && [] !== $editions,
            'editions',
            _('Other images use the WIM file of this image. Delete those images first.')
        );
        $add(
            !$move && (bool)$Image->get('protected'),
            'protected',
            _('This image is protected. Turn off Image Protected first.')
        );
        // A state that this version does not know: '' for the two it knows.
        $state = ImagingEngine::dataRefusal($Image, true);
        $add('job' !== $mode && '' !== $state, 'state', $state);
        foreach ($generations as $generation) {
            $add(
                $generation['protected'],
                'generation_protected',
                sprintf(_('Generation %d is protected. Remove the protection first.'), $generation['generation'])
            );
        }
        $add(
            !in_array($mode, ['request', 'job'], true) && [] !== $generations,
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
        $activeTask = $Image->hasActiveTask($hold);
        if ($move) {
            foreach ($editions as $edition) {
                $activeTask = (new Image($edition['id']))->hasActiveTask($hold) || $activeTask;
            }
        }
        $add(
            $activeTask,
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
            !$move && null !== (new RemoteImageManager())->linkOf($imageID),
            'remote',
            _('This image is pulled from another FOG server. Remove the link first.')
        );
        $add(
            [] !== self::_rows(
                'SELECT 1 FROM `imageOnNode` WHERE `ionImageID` = ? AND `ionMoving` = 1 LIMIT 1',
                [$imageID]
            ) || ImageMoveJob::isMoving([$imageID]),
            'moving',
            _('This image is being moved on a storage node. Try again when it is done.')
        );
        $add(
            null === ImageVerify::imageFolder('/x', $path),
            'path',
            self::_pathText()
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
     * @internal
     *
     * @return array ['nodes' => node ID => ['node', 'enabled', 'outside' (in
     *               no storage group of the image), 'places' => the key of
     *               each place => its path],
     *               'keys' => string[], 'nodeIDs' => the key of each place =>
     *               the IDs of all nodes above that have it, 'skipped' =>
     *               node ID => name, 'enabled' => the IDs of all enabled
     *               nodes]. 'nodes' has each place once, for its first node
     */
    public static function survey(Image $Image): array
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
        $survey = ['nodes' => [], 'keys' => [], 'nodeIDs' => [], 'skipped' => [], 'enabled' => []];
        foreach ($rows as list($nodeID, $name, $groupID, $enabled)) {
            $nodeID = (int)$nodeID;
            $enabled = 1 === (int)$enabled;
            $outside = !in_array((int)$groupID, $groups, true);
            $inUse = !$outside && !in_array((int)$groupID, $served, true);
            if ($enabled) {
                $survey['enabled'][] = $nodeID;
            }
            if (!$enabled && !$inUse) {
                $survey['skipped'][$nodeID] = (string)$name;
                continue;
            }
            $Node = new StorageNode($nodeID);
            foreach (array_merge(
                [(string)$Node->get('ftppath')],
                StoragePaths::ftpPathsForNodes([$nodeID])
            ) as $path) {
                $key = self::placeKey($nodeID, (string)$Node->get('ip'), $Node->sshPort(), $path);
                if (!in_array($nodeID, $survey['nodeIDs'][$key] ?? [], true)) {
                    $survey['nodeIDs'][$key][] = $nodeID;
                }
                if (in_array($key, $survey['keys'], true)) {
                    continue;
                }
                $survey['keys'][] = $key;
                $survey['nodes'][$nodeID] = $survey['nodes'][$nodeID]
                    ?? ['node' => $Node, 'enabled' => $enabled, 'outside' => $outside, 'places' => []];
                $survey['nodes'][$nodeID]['places'][$key] = self::_root($path);
            }
        }
        return $survey;
    }
    /**
     * Names one image store. Two nodes with one address, port and path are
     * one place.
     *
     * @param int    $nodeID The node.
     * @param string $ip     Its address.
     * @param int    $port   Its SSH port.
     * @param string $path   The path of the image store.
     *
     * @internal
     *
     * @return string
     */
    public static function placeKey(int $nodeID, string $ip, int $port, string $path): string
    {
        $address = strtolower(trim($ip));
        // A node with no address is no place that another one has.
        return implode('|', ['' === $address ? 'node ' . $nodeID : $address, $port, self::_root($path)]);
    }
    /**
     * Reads a name of placeKey() back.
     *
     * @param string $key The name.
     *
     * @internal
     *
     * @return string[] the address ('node ' and its ID for a node with none)
     *                  and the path of the image store
     */
    public static function placeOf(string $key): array
    {
        $parts = explode('|', $key, 3);
        return [$parts[0], $parts[2] ?? ''];
    }
    /**
     * The path of an image store with no slash at its end, '' for none.
     *
     * @param string $path The path.
     *
     * @return string
     */
    private static function _root(string $path): string
    {
        return '' === trim($path) ? '' : (rtrim($path, '/') ?: '/');
    }
    /**
     * What stops the change on the storage nodes.
     *
     * A node that the user may not see refuses with its data in each case, so
     * nobody deletes on a node that is hidden from them.
     *
     * @param Image   $Image    The image.
     * @param array   $nodes    The 'nodes' of survey().
     * @param bool    $withData as preview()
     * @param array[] $data     With $withData it gets what does not refuse:
     *                          each 'nodeID', 'key' (of the place), 'store'
     *                          (its path) and 'folder' (the full path)
     *
     * @return array[] each 'code' and 'text'
     */
    private static function _nodeRefusals(Image $Image, array $nodes, bool $withData, array &$data): array
    {
        if ([] === $nodes) {
            return [['code' => 'no_node', 'text' => self::_noNodeText()]];
        }
        $refusals = [];
        foreach ($nodes as $nodeID => $asked) {
            $named = self::mayNameNode($nodeID);
            $name = (string)$asked['node']->get('name');
            foreach (self::askNode($Image, $asked, $withData && $named, true) as $key => $findings) {
                foreach ($findings as $found) {
                    if ($withData && $named && 'data' === $found['code']) {
                        $data[] = [
                            'nodeID' => $nodeID, 'key' => $key, 'store' => $asked['places'][$key], 'folder' => $found['what']
                        ];
                        continue;
                    }
                    $refusal = self::_findingRefusal($found, $name, $named);
                    if (!in_array($refusal, $refusals, true)) {
                        $refusals[] = $refusal;
                    }
                }
            }
        }
        return $refusals;
    }
    /**
     * The refusal for one finding of askNode().
     *
     * @param array  $found The finding.
     * @param string $name  The name of the node.
     * @param bool   $named May the user see the node?
     *
     * @return array 'code' and 'text'
     */
    private static function _findingRefusal(array $found, string $name, bool $named): array
    {
        if ('unknown' === $found['code']) {
            $text = $named
                ? $found['what']
                : _('FOG cannot check a storage node that you cannot see. Ask an administrator.');
        } elseif (!$named) {
            $text = self::hiddenDataText();
        } elseif ('copy_inside' === $found['code']) {
            $text = sprintf(
                _('%1$s on the storage node %2$s holds a kept copy of another image. Move that copy out first.'),
                $found['what'],
                $name
            );
        } elseif ('copy_beside' === $found['code']) {
            $text = sprintf(
                _('%1$s on the storage node %2$s is an old copy of another image, and the delete would take it too. Move or delete that copy on the node first.'),
                $found['what'],
                $name
            );
        } elseif ('needed' === $found['code']) {
            $text = self::_neededText($found['what'], $name);
        } else {
            $text = sprintf(
                _('This image has data: %1$s on the storage node %2$s.'),
                $found['what'],
                $name
            );
        }
        return ['code' => $found['code'], 'text' => $text];
    }
    /**
     * What stops a job that deletes the files and the archived generations.
     *
     * @param Image   $Image       The image.
     * @param array   $survey      The answer of survey().
     * @param array[] $data        The files, as _nodeRefusals() gives them.
     * @param array[] $generations as ImageArchiveManager::forImage()
     *
     * @throws \Exception when a check cannot be made
     *
     * @return array[] each 'code' and 'text'
     */
    private static function _deleteRefusals(Image $Image, array $survey, array $data, array $generations): array
    {
        $imageID = (int)$Image->get('id');
        $refusals = [];
        $add = static function (bool $refused, string $code, string $text) use (&$refusals): void {
            if ($refused && !in_array(['code' => $code, 'text' => $text], $refusals, true)) {
                $refusals[] = ['code' => $code, 'text' => $text];
            }
        };
        // The nodes were asked for this folder. FileDeleter::deleteOnNode()
        // reads another one from such a path, or refuses it each time.
        $path = trim((string)$Image->get('path'), '/');
        $isOther = $path !== trim(str_replace('\\', '/', $path)) || SyncPathRules::hasDotFolder($path);
        $add($isOther, 'path', self::_pathText());
        try {
            Image::assertNotReserved($path);
        } catch (\InvalidArgumentException $e) {
            $add(
                !$isOther,
                'reserved',
                _('FOG keeps the folder of this image for itself, so it does not delete it. Move the files to another folder on each storage node, and change the path of the image first.')
            );
        }
        $add(
            (int)self::getSetting('FILEDELETEQUEUEGLOBALENABLED') < 1,
            'queue_off',
            _('The file delete queue is turned off, so FOG cannot delete the files. Turn it on in FOG Settings first.')
        );
        $add(
            [] !== $generations && (int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1,
            'verify_off',
            _('Image verification is turned off, and it deletes archived generations. Turn it on in FOG Settings first.')
        );
        foreach ($generations as $row) {
            $add(!self::mayNameNode($row['nodeID']), 'data', self::hiddenDataText());
            $add(
                'pending' === $row['state'],
                'generation_pending',
                sprintf(_('Generation %d is still being archived. Try again when it is done.'), $row['generation'])
            );
            // FOGImageVerify works for enabled nodes only.
            $add(
                !in_array($row['nodeID'], $survey['enabled'], true) && !isset($survey['skipped'][$row['nodeID']]),
                'generation_node',
                sprintf(
                    _('Generation %d is on a disabled storage node, so FOG cannot delete it. Enable the node first.'),
                    $row['generation']
                )
            );
        }
        $add(
            [] !== self::_rows(
                'SELECT 1 FROM `imageDeploySources` INNER JOIN `imageArchive` ON `iaID` = `idsArchiveID`'
                . " WHERE `iaImageID` = ? AND `idsState` IN ('preparing', 'ready') LIMIT 1",
                [$imageID]
            ),
            'archive_deploy',
            self::archiveDeployText()
        );
        $binNeeds = [];
        foreach ($data as $found) {
            $Node = $survey['nodes'][$found['nodeID']]['node'];
            $name = (string)$Node->get('name');
            // First: the text for 'pool' has the admin delete the folder.
            try {
                $isNeeded = '' !== self::userOf($Image, $Node, $found['store'], $found['folder'], $binNeeds, true);
            } catch (\DomainException $e) {
                $add(true, 'unknown', self::_unsure($name, $found['folder'], $e)['what']);
                continue;
            }
            $add($isNeeded, 'needed', self::_neededText($found['folder'], $name));
            // FileDeleter::deleteOnNode() knows only this path.
            if ($found['store'] !== self::_root((string)$Node->get('ftppath'))) {
                $add(
                    !$isNeeded,
                    'pool',
                    sprintf(
                        _('%1$s on the storage node %2$s is in another storage pool. FOG can delete only below the FTP path of the node. Delete that folder on the node first.'),
                        $found['folder'],
                        $name
                    )
                );
                continue;
            }
            // FileDeleter::deleteOnNode() refuses it each time.
            $add(
                in_array('..', StorageNode::pathParts((string)$Node->get('ftppath')), true),
                'node_path',
                sprintf(
                    _('The FTP path of the storage node %s has a .. part, so FOG deletes nothing there. Correct that path first.'),
                    $name
                )
            );
        }
        return $refusals;
    }
    /**
     * Who needs a folder on a storage node, this image aside. It is the
     * question of FileDeleter::deleteOnNode(), for each record and pool of the
     * machine too, and for a path that overlaps it on any storage node (#4176).
     * At last it asks the nodes for the ID of their image stores (#4177).
     *
     * @param Image       $Image     The image.
     * @param StorageNode $Node      The node.
     * @param string      $store     The image store.
     * @param string      $folder    The full path of a folder in it.
     * @param array       $binNeeds  as RecycleBin::itemNeedingAt()
     * @param bool        $isPreview as StoreUser::folderUser()
     *
     * @internal
     *
     * @throws \Exception when it cannot be read. A \DomainException when a
     *                    storage node must answer first (_unsure())
     *
     * @return string 'image' for an image that exists or an image store in the
     *                folder, 'deleted' for an image in Recently Deleted, ''
     *                for none
     */
    public static function userOf(
        Image $Image,
        StorageNode $Node,
        string $store,
        string $folder,
        array &$binNeeds,
        bool $isPreview = false
    ): string {
        $path = ltrim(substr($folder, strlen(rtrim($store, '/'))), '/');
        $groupID = (int)$Node->get('storagegroupID');
        $address = (string)$Node->get('ip');
        $imageID = (int)$Image->get('id');
        $record = (object)[
            'id' => (int)$Node->get('id'), 'ip' => $address, 'storagegroupID' => $groupID, 'ftppath' => (string)$Node->get('ftppath')
        ];
        $inDatabase = static function () use ($path, $groupID, $address, $store, $imageID, $record, &$binNeeds): ?array {
            if (null !== Image::folderUsedAt($path, $groupID, $address, $store, true, $imageID)) {
                return ['deleted' => false];
            }
            $other = StoragePaths::folderNeededBy($record, $store, $path, $imageID, $binNeeds);
            if (null !== $other) {
                return $other;
            }
            if (null !== RecycleBin::itemNeedingAt('image', $path, $groupID, $address, $store, $binNeeds)) {
                return ['deleted' => true];
            }
            return FileDeleter::userAnywhere('image', $path, $imageID, $binNeeds);
        };
        // The database again at the end, as FileDeleter does.
        $other = $inDatabase()
            ?? StoreUser::folderUser($record->id, $address, (int)$Node->get('sshport'), $store, $path, $imageID, $binNeeds, $isPreview)
            ?? $inDatabase();
        return null === $other ? '' : ($other['deleted'] ? 'deleted' : 'image');
    }
    /**
     * The text for an archived generation that a deploy uses.
     *
     * @internal
     *
     * @return string
     */
    public static function archiveDeployText(): string
    {
        return _('A deploy of an archived generation uses this image. Wait for it or cancel it.');
    }
    /**
     * The text for a path that names no folder of the image.
     *
     * @return string
     */
    private static function _pathText(): string
    {
        return _('The path of this image is not a folder inside the image store. Correct the path first.');
    }
    /**
     * The text for a folder that another image needs.
     *
     * @param string $folder The full path of it.
     * @param string $name   The name of the node.
     *
     * @return string
     */
    private static function _neededText(string $folder, string $name): string
    {
        return sprintf(
            _('Another image, or an image in Recently Deleted, still needs %1$s on the storage node %2$s. FOG also counts a path of another storage node, because two storage nodes can use the same folder.'),
            $folder,
            $name
        );
    }
    /**
     * The text for data on a node that the user may not see.
     *
     * @internal
     *
     * @return string
     */
    public static function hiddenDataText(): string
    {
        return _('This image has data on a storage node that you cannot see. Ask an administrator.');
    }
    /**
     * Asks one storage node for data of the image.
     *
     * What cannot be read is "unknown", never "no data". This is the one rule
     * for "has data": the preview, the change and ImageEngineJob ask here.
     *
     * @param Image $Image  The image.
     * @param array $asked  One row of the 'nodes' of survey().
     * @param bool  $copies True to look also for kept copies of other images
     *                      that a delete of the data must not take
     * @param bool  $isPreview as StoreUser::folderUser()
     *
     * @internal
     *
     * @return array[] the key of each place => its findings, each 'code' and
     *                 'what': 'unknown' and a text that can name the node, or
     *                 'data' and the full path of it. An 'unknown' can have
     *                 the 'nodeID' of another node to look at. With $copies also the
     *                 ones of _copiesOfOthers(). [] for a place with no data
     */
    public static function askNode(Image $Image, array $asked, bool $copies = false, bool $isPreview = false): array
    {
        $Node = $asked['node'];
        $name = (string)$Node->get('name');
        $silent = array_fill_keys(array_keys($asked['places']), [[
            'code' => 'unknown',
            'what' => sprintf(
                $asked['enabled']
                    ? _('FOG cannot connect to the storage node %s, so it cannot check it for data. Start the node, or disable it in FOG if it is retired.')
                    : _('FOG cannot connect to the storage node %s, so it cannot check it for data. The node is disabled, but its storage group has no other node to use. Start the node, or enable another node in that group.'),
                $name
            )
        ]]);
        try {
            if ('' === trim((string)$Node->get('ip')) || '' === trim((string)$Node->get('user'))) {
                self::_log($name, 'it has no address or no user');
                return $silent;
            }
            if (!self::_answers($Node)) {
                self::_log($name, 'the SSH port does not answer');
                return $silent;
            }
            if (!$Node->sftpConnect(self::$FOGSSH)) {
                self::_log($name, self::$FOGSSH->failureText('SSH or SFTP failed at: ' . self::$FOGSSH->lastFailure()));
                return $silent;
            }
            $answer = [];
            foreach ($asked['places'] as $key => $place) {
                $others = [];
                $findings = self::_askPlace($Image, $name, $place, $others);
                $answer[$key] = $copies
                    ? array_merge($findings, self::_copiesOfOthers($Image, $Node, $place, $findings, $others, $isPreview))
                    : $findings;
            }
            return $answer;
        } catch (\Throwable $e) {
            // \Error too: an ssh2 call on a session that is gone is one.
            self::_log($name, self::shortName($e) . ': ' . $e->getMessage());
            return $silent;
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
     * @param Image    $Image  The image.
     * @param string   $name   The name of the node.
     * @param string   $place  The image store.
     * @param string[] $others It gets the full path of each kept copy beside
     *                         the folder that has the ID of another image.
     *                         They are no data of this one.
     *
     * @return array[] the findings, as askNode() gives them
     */
    private static function _askPlace(Image $Image, string $name, string $place, array &$others): array
    {
        $folder = (string)ImageVerify::imageFolder($place, $Image->get('path'));
        // $folder would name a path that nobody set.
        if ('' === $place) {
            self::_log($name, 'it has no FTP path');
            return [[
                'code' => 'unknown',
                'what' => sprintf(
                    _('The storage node %s has no FTP path, so FOG cannot check it for data. Set its FTP path first.'),
                    $name
                )
            ]];
        }
        // On an unmounted disk every image looks deleted.
        $mounted = @self::$FOGSSH->sftp_lstat(rtrim($place, '/') . '/' . StoreId::MOUNT_FILE);
        if (!$mounted || WimImport::TYPE_FILE !== ($mounted['mode'] & WimImport::TYPE_MASK)) {
            self::_log($name, "$place has no " . StoreId::MOUNT_FILE);
            return [[
                'code' => 'unknown',
                'what' => sprintf(
                    _('The folder %1$s on the storage node %2$s has no .mntcheck file. Mount the disk. If it is mounted, create that empty file.'),
                    $place,
                    $name
                )
            ]];
        }
        $findings = [];
        $stat = @self::$FOGSSH->sftp_lstat($folder);
        if (!$stat) {
            if (!self::$FOGSSH->isGone($folder)) {
                $findings[] = self::_unreadable($name, $folder, 'could not be read');
            }
        } elseif (WimImport::TYPE_FOLDER !== ($stat['mode'] & WimImport::TYPE_MASK)) {
            $findings[] = ['code' => 'data', 'what' => $folder];
        } else {
            $files = self::$FOGSSH->listDir($folder);
            if (null === $files) {
                $findings[] = self::_unreadable($name, $folder, 'could not be read');
            } elseif ([] !== $files) {
                $findings[] = ['code' => 'data', 'what' => $folder];
            }
        }
        // A capture can have kept an older copy beside the folder (#3494). A
        // copy that names no image goes to the next image with this path.
        $slash = (int)strrpos($folder, '/');
        $parent = substr($folder, 0, $slash) ?: '/';
        if (self::$FOGSSH->isGone($parent)) {
            return $findings;
        }
        $names = self::$FOGSSH->listDir($parent);
        if (null === $names) {
            $findings[] = self::_unreadable($name, $parent, 'could not be read');
            return $findings;
        }
        foreach ($names as $file) {
            $kept = Image::keptName($file, substr($folder, $slash + 1));
            if (null === $kept) {
                continue;
            }
            $copy = rtrim($parent, '/') . '/' . $file;
            if (in_array($kept['image'], [0, (int)$Image->get('id')], true)) {
                $findings[] = ['code' => 'data', 'what' => $copy];
            } else {
                $others[] = $copy;
            }
        }
        return $findings;
    }
    /**
     * Looks for kept copies of other images that a delete of the data of an
     * image must not take, over the open session.
     *
     * FileDeleter::deleteOnNode() takes the copies beside the folder too,
     * also one whose image is gone, and the admin did not confirm that. It
     * keeps one of an image in Recently Deleted, but then it says USED after
     * it deleted the folder. It keeps one of an image that exists and says
     * nothing, so such a copy is no finding.
     *
     * @param Image       $Image    The image.
     * @param StorageNode $Node     The node.
     * @param string      $place    The image store.
     * @param array[]     $findings The answer of _askPlace().
     * @param string[]    $others   The copies beside the folder, from there.
     * @param bool        $isPreview as StoreUser::folderUser()
     *
     * @return array[] [] when there is no data. Else more findings, as
     *                 askNode() gives them: 'copy_inside' and the folder that
     *                 holds a copy, 'copy_beside' and the copy, or 'needed'
     *                 and the copy
     */
    private static function _copiesOfOthers(
        Image $Image,
        StorageNode $Node,
        string $place,
        array $findings,
        array $others,
        bool $isPreview
    ): array {
        $data = array_column(
            array_filter($findings, static function (array $found): bool {
                return 'data' === $found['code'];
            }),
            'what'
        );
        if ([] === $data) {
            return [];
        }
        $binNeeds = [];
        $inside = static function (string $folder) use ($Image, $Node, $place, &$binNeeds): string {
            $copy = Image::keptCopyInside(
                self::$FOGSSH,
                $folder,
                (int)$Node->get('storagegroupID'),
                (string)$Node->get('ip'),
                $place,
                (int)$Image->get('id'),
                $binNeeds
            );
            if (null === $copy) {
                return '';
            }
            self::_log((string)$Node->get('name'), $copy['path'] . ' is a kept copy of another image');
            return 'copy_inside';
        };
        $beside = static function (string $copy) use ($Image, $Node, $place, $isPreview, &$binNeeds): string {
            $codes = ['image' => '', 'deleted' => 'needed', '' => 'copy_beside'];
            return $codes[self::userOf($Image, $Node, $place, $copy, $binNeeds, $isPreview)];
        };
        $copies = [];
        foreach ([[$data, $inside], [$others, $beside]] as list($folders, $codeOf)) {
            foreach ($folders as $folder) {
                try {
                    $code = $codeOf($folder);
                } catch (\DomainException $e) {
                    $copies[] = self::_unsure((string)$Node->get('name'), $folder, $e);
                    continue;
                } catch (\Exception $e) {
                    $copies[] = self::_unreadable((string)$Node->get('name'), $folder, $e->getMessage());
                    continue;
                }
                if ('' !== $code) {
                    $copies[] = ['code' => $code, 'what' => $folder];
                }
            }
        }
        return $copies;
    }
    /**
     * The finding for a folder that cannot be read.
     *
     * @param string $name The name of the node.
     * @param string $what The folder.
     * @param string $why  What failed, for the log.
     *
     * @return array 'code' and 'what'
     */
    private static function _unreadable(string $name, string $what, string $why): array
    {
        self::_log($name, "$what $why");
        return [
            'code' => 'unknown',
            'what' => sprintf(_('FOG cannot read %1$s on the storage node %2$s. Check its permissions.'), $what, $name)
        ];
    }
    /**
     * The finding for a folder that a storage node record needs, when nobody
     * can tell whether that record is the same machine (#3882). Only the log
     * names the record: the user may not be allowed to see it.
     *
     * A node that does not say which image store it has is another reason
     * (#4177). Its text names the node to a user who may see it. Each
     * other reason of StoreUnread has a text that names no other node: the user
     * may not be allowed to see it.
     *
     * @param string           $name The name of the node.
     * @param string           $what The folder.
     * @param \DomainException $e    From StoragePaths::folderNeededBy() or
     *                               StoreUser::folderUser().
     *
     * @return array 'code', 'what', and 'nodeID' for the node to look at, 0
     *               when the error names none
     */
    private static function _unsure(string $name, string $what, \DomainException $e): array
    {
        self::_log($name, "$what: " . $e->getMessage());
        $silentID = (int)$e->getCode();
        $texts = [
            StoreUnread::SAME_ID => _('FOG cannot tell whether another storage node uses %1$s on the storage node %2$s: two folders have the same image store ID in their .fog-store-id file. The FOG log names both. If they are not the same folder, delete the .fog-store-id file and the .fog-store-id.copy file in the one that is no image store.'),
            StoreUnread::LIMIT => _('FOG cannot tell whether another storage node uses %1$s on the storage node %2$s: too many folders have the files of an image store. The FOG log names one. In each folder that is no image store, delete the .fog-store-id file and the .mntcheck file.'),
            StoreUnread::OTHER => _('FOG cannot tell whether another image still needs %1$s on the storage node %2$s. The FOG log has the reason. FOG checks again before it deletes the files.')
        ];
        if ($e instanceof StoreUnread && isset($texts[$e->reason])) {
            return ['code' => 'unknown', 'nodeID' => $silentID, 'what' => sprintf($texts[$e->reason], $what, $name)];
        }
        if ($e instanceof StoreUnread) {
            return [
                'code' => 'unknown',
                'nodeID' => $silentID,
                'what' => sprintf(
                    self::mayNameNode($silentID)
                        ? _('FOG cannot tell whether another image still needs %1$s on the storage node %2$s: it cannot read the image folder of the storage node %3$s. Check that this node is on and that its disk is mounted.')
                        : _('FOG cannot tell whether another image still needs %1$s on the storage node %2$s: it cannot read the image folder of a storage node that you cannot see. Ask an administrator.'),
                    $what,
                    $name,
                    (string)(new StorageNode($silentID))->get('name')
                )
            ];
        }
        return [
            'code' => 'unknown',
            'nodeID' => $silentID,
            'what' => sprintf(
                _('FOG cannot tell whether another storage node is the same machine as %2$s and still needs %1$s. The FOG log names that storage node. Correct its address first.'),
                $what,
                $name
            )
        ];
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
            self::lockUnchanged($Image);
            $refusals = self::databaseRefusals($Image, true);
            if ([] !== $refusals) {
                throw self::refuseAll($refusals);
            }
            // A node that was enabled since the checks was not asked.
            if (!hash_equals(self::token($Image, self::survey($Image)), $token)) {
                throw self::changed();
            }
            return self::applySwitch($Image, $engine);
        });
    }
    /**
     * Locks the row of the image, and refuses one that is not as the checks
     * read it. Call it first in a transaction.
     *
     * An edit of the image and a new task take no folder lock. Both wait for
     * this row from here on, and later reads are later than the lock.
     *
     * @param Image $Image The image, as the checks read it.
     *
     * @throws \Exception 409 when it changed
     *
     * @internal
     *
     * @return void
     */
    public static function lockUnchanged(Image $Image): void
    {
        $stored = self::_rows(
            'SELECT `imageEngine`, `imagePath`, `imageGeneration`, `imageDataState`, `imageProtect`,'
            . ' `imageWimSourceID` FROM `images` WHERE `imageID` = ? FOR UPDATE',
            [(int)$Image->get('id')]
        );
        $checked = array_map(static function (string $field) use ($Image): string {
            return (string)$Image->get($field);
        }, ['engine', 'path', 'generation', 'dataState', 'protected', 'wimSourceID']);
        if ([] === $stored || $checked !== array_map('strval', $stored[0])) {
            throw self::changed();
        }
    }
    /**
     * Stores the new engine, and sets what belongs to the old one to its
     * default. It checks nothing: the caller made every check, and holds the
     * transaction and the lock on the row of the image.
     *
     * @param Image  $Image  The image, as it is stored.
     * @param string $engine The new engine.
     *
     * @throws \Throwable when a write fails, so the caller rolls back
     *
     * @internal
     *
     * @return array as change()
     */
    public static function applySwitch(Image $Image, string $engine): array
    {
        $imageID = (int)$Image->get('id');
        $generation = (int)$Image->get('generation') + 1;
        // Not through Image::save(), which refuses another engine for every
        // other writer. The save after it sends the webhook event.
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
        self::forgetCopies($imageID, $generation);
        self::endAccess($imageID);
        return [
            'engine' => $engine,
            'from' => (string)$Image->get('engine'),
            'generation' => $generation
        ];
    }
    /**
     * Forgets the newest copy of an image and the checksums of its older
     * generations. Call it in the transaction that raises the generation.
     *
     * @param int $imageID    The image.
     * @param int $generation The new generation.
     *
     * @internal
     *
     * @return void
     */
    public static function forgetCopies(int $imageID, int $generation): void
    {
        self::_run(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = 0, `igaNewestSince` = NULL WHERE `igaImageID` = ?',
            [$imageID]
        );
        (new ImageManifestFileManager())->purgeOlder($imageID, $generation);
    }
    /**
     * Ends the open transfers of an image and revokes its boot PINs. Call it
     * in a transaction.
     *
     * @param int $imageID The image.
     *
     * @throws \RuntimeException when a PIN still works
     *
     * @internal
     *
     * @return void
     */
    public static function endAccess(int $imageID): void
    {
        self::_run('DELETE FROM `contentTransfers` WHERE `ctImageID` = ?', [$imageID]);
        BootPin::revokeForImages([$imageID], 'imaging engine changed');
        // revoke() answers false for a write that failed.
        if ([] !== self::_rows(
            'SELECT 1 FROM `bootPins` WHERE `bpScope` = ? AND `bpTargetID` = ? AND `bpRevoked` = 0 LIMIT 1',
            [BootPin::SCOPE_IMAGE, $imageID]
        )) {
            throw new \RuntimeException('a boot PIN of the image was not revoked');
        }
    }
    /**
     * The fields that belong to the files or to the engine, as a new image
     * has them. wimFastStartupOff is not here: both engines use it (#4014).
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
     * @internal
     *
     * @return bool
     */
    public static function mayNameNode(int $nodeID): bool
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
     * @internal
     *
     * @return \Exception
     */
    public static function changed(): \Exception
    {
        return self::refuse(_('The image or a storage node changed after the preview. Open the preview again.'));
    }
    /**
     * One refusal with every reason.
     *
     * @param array[] $refusals each 'code' and 'text'
     *
     * @internal
     *
     * @return \Exception
     */
    public static function refuseAll(array $refusals): \Exception
    {
        return self::refuse(implode(' ', array_column($refusals, 'text')));
    }
    /**
     * A refusal: the image or a storage node does not allow the change.
     *
     * @param string $text The text for the admin.
     *
     * @internal
     *
     * @return \Exception
     */
    public static function refuse(string $text): \Exception
    {
        return new \Exception($text, HTTPResponseCodes::HTTP_CONFLICT);
    }
}
