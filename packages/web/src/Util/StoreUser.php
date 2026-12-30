<?php
/**
 * Who uses an image folder through another storage node (#4177).
 *
 * PHP version 7.4+
 *
 * @category StoreUser
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Exception\StoreUnread;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\StorageNode;
use FOG\Service\ImagePull;

/**
 * Two nodes can mount one store at two depths: "win" on one of them is
 * "images/win" on the other. The paths do not show it. The ID in the store
 * (StoreId) does.
 *
 * It only adds reasons to keep files. So a caller asks it after each check
 * that reads the database alone found nobody, and then asks the database once
 * more. "Nobody" needs an answer: a disk that is not mounted gives none.
 *
 * One object is the check of one folder, so nothing of it stays for the next
 * one. StoreNodes keeps the sessions and the answers of the nodes for a pass.
 *
 * @category StoreUser
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreUser extends FOGBase
{
    /**
     * How many levels below a folder _storeIn() looks for a store.
     *
     * @var int
     */
    const LEVELS = 4;
    /**
     * How many folders _storeIn() looks in.
     *
     * @var int
     */
    const FOLDERS = 1000;
    /**
     * How many folders with an ID or a .mntcheck file get a probe file, or a look
     * for each image, in one check. A probe can take a second, and a client can
     * write these files into many folders.
     *
     * @var int
     */
    const PROBES = 5;
    /**
     * What is in the log since clear(), so each line is there once.
     *
     * @var array<string, true>
     */
    private static $_logged = [];
    /**
     * The node of the folder.
     *
     * @var int
     */
    private $_nodeID;
    /**
     * The image store of the folder, with no slash at the end.
     *
     * @var string
     */
    private $_root;
    /**
     * The names in the path of the folder in the store.
     *
     * @var string[]
     */
    private $_parts;
    /**
     * True in a web request, which writes nothing.
     *
     * @var bool
     */
    private $_isPreview;
    /**
     * Node ID => folder => the ID that FOG read there before.
     *
     * @var array<int, array<string, string>>
     */
    private $_recorded;
    /**
     * True for the old folder of an image that FOG moved (#3128).
     *
     * @var bool
     */
    private $_isMove = false;
    /**
     * What StoreId::look() says of the store now.
     *
     * @var string
     */
    private $_own = '';
    /**
     * The answer of _readImages().
     *
     * @var array[]
     */
    private $_images = [];
    /**
     * The answer of StoreNodes::roots().
     *
     * @var array<int, string[]>
     */
    private $_roots = [];
    /**
     * The answers of _shared(), one for each pair of folders.
     *
     * @var array<string, bool|StoreUnread>
     */
    private $_probed = [];
    /**
     * The folders of _countFolder().
     *
     * @var array<string, true>
     */
    private $_counted = [];
    /**
     * The answer of _lostStores(), null before the first call.
     *
     * @var array[]|null
     */
    private $_lost = null;
    /**
     * Whether the folder holds one that can be a store of any image.
     *
     * @var bool
     */
    private $_hasStore = false;
    /**
     * The folders with an ID that FOG knows no store for.
     *
     * @var string[]
     */
    private $_unknown = [];
    /**
     * The folders of images that did not say which store they are, each [the
     * node ID, the folder, the store that was looked for].
     *
     * @var array[]
     */
    private $_silent = [];

    /**
     * Forgets what it read, and closes its sessions. Call it at the start of a
     * pass: an old answer must not decide about a delete.
     *
     * @return void
     */
    public static function clear(): void
    {
        StoreNodes::clear();
        self::$_logged = [];
    }

    /**
     * An image that needs a folder through another node, or an image store in
     * the folder. Images only. It changes nothing on the nodes, but it can
     * write a probe file and remove it (_shared()). A preview writes nothing.
     *
     * When the store of the folder never had an ID, only the stores around and
     * in the folder are looked for.
     *
     * @param int    $nodeID        the node of the folder
     * @param string $address       its address, as the caller knows it
     * @param int    $sshPort       its SSH port, as the caller knows it, 0 for
     *                              the one of the settings
     * @param string $root          the image store of the folder, its FTP path
     * @param string $path          the folder, relative to $root
     * @param int    $exceptImageID a live image that does not count, 0 for none
     * @param array  $binNeeds      as RecycleBin::itemNeedingAt()
     * @param bool   $isPreview     true in a web request, which must write
     *                              nothing and must not read the folder of
     *                              each image: it leaves out an image whose
     *                              own folder is the whole store
     * @param array|null $movedPlacement for the old folder of an image that FOG
     *                              moved: `imageID` and `nodeID`. That image
     *                              does not count on that node, and a doubt is
     *                              an exception. Null for a delete
     *
     * @throws StoreUnread when nobody can tell. Its code is the node ID
     * @throws \Exception  when a read of the database fails. Each time the
     *                     caller keeps the folder
     *
     * @return array|null as StoragePaths::folderNeededBy(). 'limit' is there
     *                    when the folder is too large to look through
     */
    public static function folderUser(
        int $nodeID,
        string $address,
        int $sshPort,
        string $root,
        string $path,
        int $exceptImageID,
        array &$binNeeds,
        bool $isPreview = false,
        ?array $movedPlacement = null
    ): ?array {
        $recorded = StorePlaces::recorded();
        // No store has an ID yet. Then no answer of a node can name one.
        if ([] === $recorded) {
            if (null !== $movedPlacement) {
                throw self::_unread($nodeID, $root);
            }
            return null;
        }
        StoreNodes::refresh();
        // The caller deletes at the address that it read. This check would
        // ask another machine.
        if (StoreNodes::address($nodeID) !== trim($address) || StoreNodes::port($nodeID) !== StorageNode::resolveSshPort($sshPort)) {
            throw new StoreUnread(
                sprintf(_('The storage node %s has another address or SSH port now, so FOG checks the folder again later.'), StoreNodes::name($nodeID)),
                $nodeID,
                StoreUnread::OTHER
            );
        }
        return (new self($nodeID, $root, $path, $isPreview, $recorded))->_find($exceptImageID, $binNeeds, $movedPlacement);
    }

    /**
     * The check of one folder. Not the constructor of FOGBase: that is for a
     * page or a service.
     *
     * @param int                               $nodeID    as folderUser()
     * @param string                            $root      as folderUser()
     * @param string                            $path      as folderUser()
     * @param bool                              $isPreview as folderUser()
     * @param array<int, array<string, string>> $recorded  as StorePlaces::recorded()
     *
     * @return void
     */
    private function __construct(int $nodeID, string $root, string $path, bool $isPreview, array $recorded)
    {
        $this->_nodeID = $nodeID;
        $this->_root = rtrim($root, '/');
        $this->_parts = StorageNode::pathParts($path);
        $this->_isPreview = $isPreview;
        $this->_recorded = $recorded;
    }

    /**
     * The answer of folderUser().
     *
     * @param int   $exceptImageID as folderUser()
     * @param array $binNeeds      as folderUser()
     *
     * @throws \Exception as folderUser()
     *
     * @return array|null as folderUser()
     */
    private function _find(int $exceptImageID, array &$binNeeds, ?array $movedPlacement): ?array
    {
        $this->_isMove = null !== $movedPlacement;
        // Read again each time. It also shows that the session still works.
        $own = StoreNodes::look($this->_nodeID, $this->_root, true);
        if (null === $own) {
            throw self::_unread($this->_nodeID, $this->_root);
        }
        $this->_own = $own;
        $this->_images = self::_readImages($exceptImageID, $binNeeds, $movedPlacement);
        $this->_roots = StoreNodes::roots();
        $user = $this->_userAround() ?? $this->_storeIn() ?? $this->_userOfRoot();
        if (null !== $user) {
            return $user;
        }
        if ($this->_isChanged($exceptImageID, $movedPlacement)) {
            throw new StoreUnread(
                sprintf(
                    _('An image or a storage node that can need %1$s on the storage node %2$s changed during the check, so FOG checks the folder again later.'),
                    $this->_top(),
                    StoreNodes::name($this->_nodeID)
                ),
                $this->_nodeID,
                StoreUnread::OTHER
            );
        }
        if (null !== $movedPlacement && ($this->_unknown || $this->_silent)) {
            throw self::_unread($this->_nodeID, $this->_root);
        }
        // Not before: the folder could have a user.
        foreach ($this->_unknown as $folder) {
            self::_logUnknown($this->_nodeID, $folder);
        }
        // A preview deletes nothing, and the line says that the delete runs.
        foreach ($this->_isPreview ? [] : $this->_silent as list($otherID, $folder, $store)) {
            $this->_logSilent($otherID, $folder, $store);
        }
        return null;
    }

    /** The full path of the folder. */
    private function _top(): string
    {
        return implode('/', array_merge([$this->_root], $this->_parts));
    }

    /**
     * Whether an image got a place since the check began that can need the
     * folder: a new or a moved image, another group, node or image folder. The
     * nodes can take long to answer. The next check has the place from the
     * start, so a busy server deletes too.
     *
     * @param int $exceptImageID as folderUser()
     *
     * @throws \Exception as _readImages()
     *
     * @return bool
     */
    private function _isChanged(int $exceptImageID, ?array $movedPlacement): bool
    {
        // Recently Deleted too, so not the answer that the caller keeps.
        $binNeeds = [];
        $now = self::_spots(self::_readImages($exceptImageID, $binNeeds, $movedPlacement), StoreNodes::roots());
        foreach (array_diff_key($now, self::_spots($this->_images, $this->_roots)) as list($nodeID, $root, $stored)) {
            if ($this->_isNearby($nodeID, $root, StorageNode::pathParts($stored))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The folder of each image on each node where it can have files.
     *
     * @param array[]              $images as _readImages()
     * @param array<int, string[]> $roots  as StoreNodes::roots()
     *
     * @return array<string, array{int, string, string}> the node ID, its image
     *                                                   folder and the path
     */
    private static function _spots(array $images, array $roots): array
    {
        $spots = [];
        foreach ($images as $image) {
            foreach ($image['nodes'] as $nodeID) {
                foreach ($roots[$nodeID] ?? [] as $root) {
                    $spot = [$nodeID, $root, $image['stored']];
                    $spots[serialize($spot)] = $spot;
                }
            }
        }
        return $spots;
    }

    /**
     * Whether an image can need the folder at another depth, by its path. The
     * whole paths do not count: the caller compares them after this check.
     *
     * @param int      $nodeID  a node of the image
     * @param string   $root    the image folder of the node
     * @param string[] $folders the names in the image path
     *
     * @return bool
     */
    private function _isNearby(int $nodeID, string $root, array $folders): bool
    {
        $tails = static function (array $names): array {
            $tails = [];
            for ($depth = 0; $depth < count($names); $depth++) {
                $tails[] = StorageNode::plainPath(implode('/', array_slice($names, $depth)));
            }
            return $tails;
        };
        $mine = $tails($this->_parts);
        $others = $tails($folders);
        if ([] === $others || Image::isOverlap($mine[0], $others[0])) {
            return false;
        }
        if ($this->_hasStore) {
            return true;
        }
        foreach ($mine as $path) {
            foreach ($others as $other) {
                if (Image::isOverlap($path, $other)) {
                    return true;
                }
            }
        }
        // The whole store as the folder of the image. A folder with neither
        // file of a store is no store.
        return !$this->_isPreview
            && StoreId::NO_STORE !== StoreNodes::look($nodeID, implode('/', array_merge([$root], $folders)), true);
    }

    /**
     * An image of a smaller store that the folder is in: a store that has its
     * top between the folder and the root. A node that has this store in a
     * larger one is asked as in _userOutside().
     *
     * A copy of a store has its ID too, so _shared() asks more. A preview does
     * not: there the ID is enough.
     *
     * @throws StoreUnread
     *
     * @return array|null as folderUser()
     */
    private function _userAround(): ?array
    {
        for ($depth = 1; $depth < count($this->_parts); $depth++) {
            $folder = $this->_root . '/' . implode('/', array_slice($this->_parts, 0, $depth));
            $id = StoreNodes::look($this->_nodeID, $folder, true);
            if (null === $id || $this->_isOtherNow($this->_nodeID, $folder, $id)) {
                throw self::_unread($this->_nodeID, $folder);
            }
            if (StoreId::NO_STORE === $id) {
                continue;
            }
            $rest = array_slice($this->_parts, $depth);
            if (!StoreId::isId($id)) {
                $place = $this->_lostStoreAt($folder);
                if (null === $place) {
                    continue;
                }
                foreach ($this->_imagesOver($rest, [$place]) as $image) {
                    return self::_user($image);
                }
                // No image of that node needs it. But which store it is on
                // each other node is not known, so FOG waits for the ID.
                throw $this->_damaged($folder, $place);
            }
            $places = StorePlaces::places($id);
            if ([] === $places) {
                $this->_unknown[] = $folder;
            }
            $user = $this->_userAt($folder, $id, $rest, $places) ?? $this->_userOutside($folder, $id, $rest);
            if (null !== $user) {
                return $user;
            }
        }
        return null;
    }

    /**
     * An image of a store in the places where FOG knows it from.
     *
     * @param string   $folder the store
     * @param string   $id     its ID
     * @param string[] $rest   the names in the path of the folder in the store
     * @param array[]  $places each 'node' and 'path'
     *
     * @throws StoreUnread
     *
     * @return array|null as folderUser()
     */
    private function _userAt(string $folder, string $id, array $rest, array $places): ?array
    {
        $images = $this->_imagesOver($rest, $places);
        if ($this->_isPreview) {
            return [] === $images ? null : self::_user(reset($images));
        }
        $nodeIDs = [] === $images ? [] : array_merge(...array_column($images, 'nodes'));
        $asked = array_filter($places, static function (array $place) use ($nodeIDs): bool {
            return in_array($place['node'], $nodeIDs, true);
        });
        $unread = null;
        foreach ($this->_shared($folder, $id, $asked) as $key => $isShared) {
            if (true === $isShared) {
                foreach ($this->_imagesOver($rest, [$places[$key]]) as $image) {
                    return self::_user($image);
                }
            }
            $unread = $unread ?? ($isShared instanceof StoreUnread ? $isShared : null);
        }
        if (null !== $unread) {
            throw $unread;
        }
        return null;
    }

    /**
     * The images that can have files on a node of these places, with a path
     * that overlaps.
     *
     * @param string[] $rest   the names in the path of the folder
     * @param array[]  $places each 'node' and 'path'
     *
     * @return array[] as _readImages()
     */
    private function _imagesOver(array $rest, array $places): array
    {
        $path = StorageNode::plainPath(implode('/', $rest));
        $nodeIDs = array_column($places, 'node');
        return array_values(array_filter($this->_images, static function (array $image) use ($path, $nodeIDs): bool {
            return array_intersect($nodeIDs, $image['nodes']) && Image::isOverlap($path, $image['path']);
        }));
    }

    /**
     * An image store in the folder, or the folder itself.
     *
     * A link is not followed: a delete takes the link, not what it points to.
     * The folders of FOG itself hold no store, and they can hold many files.
     *
     * @throws StoreUnread
     *
     * @return array|null as folderUser()
     */
    private function _storeIn(): ?array
    {
        $top = $this->_top();
        $ssh = StoreNodes::session($this->_nodeID, $top);
        if (null === $ssh) {
            throw self::_unread($this->_nodeID, $top);
        }
        $isFolder = function (string $path) use ($ssh): bool {
            $stat = @$ssh->sftp_lstat($path);
            if (false === $stat && !$ssh->isGone($path)) {
                throw self::_unread($this->_nodeID, $path);
            }
            return is_array($stat) && 0040000 === ((int)($stat['mode'] ?? 0) & 0170000);
        };
        $limit = self::_store($this->_nodeID, $top, true);
        $todo = $isFolder($top) ? [[$top, 0]] : [];
        for ($done = 0; $done < count($todo); $done++) {
            if ($done >= self::FOLDERS) {
                return $limit;
            }
            list($folder, $level) = $todo[$done];
            $names = $ssh->listDir($folder);
            if (null === $names) {
                throw self::_unread($this->_nodeID, $folder);
            }
            if (array_intersect([StoreId::FILE, StoreId::MOUNT_FILE], $names)) {
                $id = StoreId::look($ssh, $folder);
                if (null === $id) {
                    throw self::_unread($this->_nodeID, $folder);
                }
                $user = null;
                if (StoreId::isId($id)) {
                    $user = $this->_storeAt($folder, $id);
                } elseif (StoreId::NO_STORE !== $id) {
                    $place = $this->_lostStoreAt($folder);
                    $user = null === $place ? null : self::_store($place['node'], $place['path']);
                }
                if (null !== $user) {
                    return $user;
                }
            }
            foreach (array_diff($names, [StoreId::FILE, StoreId::COPY, StoreId::MOUNT_FILE, ImageChunker::CHUNK_DIR, ImagePull::PULL_DIR]) as $name) {
                if (!$isFolder($folder . '/' . $name)) {
                    continue;
                }
                if ($level >= self::LEVELS) {
                    return $limit;
                }
                $todo[] = [$folder . '/' . $name, $level + 1];
            }
        }
        return null;
    }

    /**
     * The store that a folder with an ID is, or an image that needs it.
     *
     * A client can write an ID into its own image files, and a copy of a store
     * has its ID too, so _shared() asks more. A preview goes by the name:
     * the ID counts in a folder with the same name as the one that FOG knows it
     * from. A store with the path "/" has no name to compare, so it counts.
     *
     * A folder that is none of the places can be a store too: its node is gone,
     * and another node still has it in a larger store. So each image is looked
     * for in it, as in _userOutside().
     *
     * @param string $folder the folder
     * @param string $id     the ID in it
     *
     * @throws StoreUnread
     *
     * @return array|null as folderUser()
     */
    private function _storeAt(string $folder, string $id): ?array
    {
        $places = StorePlaces::places($id);
        foreach ($this->_isPreview ? $places : [] as $place) {
            if (in_array(self::_lastName($place['path']), ['', self::_lastName($folder)], true)) {
                return self::_store($place['node'], $place['path']);
            }
        }
        $unread = null;
        foreach ($this->_shared($folder, $id, $places) as $key => $isShared) {
            if (true === $isShared) {
                return self::_store($places[$key]['node'], $places[$key]['path']);
            }
            $unread = $unread ?? ($isShared instanceof StoreUnread ? $isShared : null);
        }
        if (null !== $unread) {
            throw $unread;
        }
        $this->_unknown[] = $folder;
        $this->_hasStore = true;
        $this->_countFolder($this->_nodeID, $folder);
        return $this->_userOutside($folder, $id, []);
    }

    /**
     * The store that a folder is, when it shows no ID now. A store
     * that FOG knows and that shows its ID is another one. So only the stores
     * that do not show theirs are asked.
     *
     * @param string $folder the folder
     *
     * @throws StoreUnread when one of them can be the folder, but nobody can
     *                     tell. That is also when the probe file is not seen:
     *                     the disk of that store is possibly not mounted
     *
     * @return array|null 'node' and 'path', null when each store shows its ID
     */
    private function _lostStoreAt(string $folder): ?array
    {
        $lost = $this->_lostStores();
        if ([] === $lost) {
            return null;
        }
        $this->_countFolder($this->_nodeID, $folder);
        if (!$this->_isPreview) {
            $found = array_search(true, $this->_ask($folder, $lost)[0], true);
            if (false !== $found) {
                return $lost[$found];
            }
        }
        throw $this->_damaged($folder, $lost[0]);
    }

    /**
     * The places that do not show the ID that FOG read there before.
     *
     * @return array[] each 'node' and 'path'
     */
    private function _lostStores(): array
    {
        if (null === $this->_lost) {
            $this->_lost = [];
            foreach ($this->_recorded as $nodeID => $folders) {
                foreach ($folders as $folder => $id) {
                    $path = '/' . $folder;
                    if ($id !== StoreNodes::look($nodeID, $path, true)) {
                        $this->_lost[] = ['node' => $nodeID, 'path' => $path];
                    }
                }
            }
        }
        return $this->_lost;
    }

    /** The error for a folder that can be a store that does not show its ID. */
    private function _damaged(string $folder, array $place): StoreUnread
    {
        return new StoreUnread(
            sprintf(
                _('The folder %1$s on the storage node %2$s has a .mntcheck or .fog-store-id file and no image store ID, and the image store %3$s of the storage node %4$s does not show its ID now. So FOG cannot tell whether they are one folder. Check that the disk of that store is mounted. If the first folder is no image store, delete both files in it.'),
                $folder,
                StoreNodes::name($this->_nodeID),
                $place['path'],
                StoreNodes::name($place['node'])
            ),
            $place['node'],
            StoreUnread::OTHER
        );
    }

    /**
     * _userOutside() for the store of the folder itself.
     *
     * A store that had an ID and does not show it now is damaged, or it is a
     * new one. The ID that FOG read before is used then. A store that never had
     * an ID cannot be found on another node.
     *
     * @throws StoreUnread
     *
     * @return array|null as folderUser()
     */
    private function _userOfRoot(): ?array
    {
        $isShown = StoreId::isId($this->_own);
        $id = $isShown ? $this->_own : ($this->_recorded[$this->_nodeID][StorePlaces::spelled($this->_root)] ?? null);
        return null === $id ? null : $this->_userOutside($this->_root, $id, $this->_parts, $isShown);
    }

    /**
     * An image of a larger store that has a store in it. The node of the folder
     * cannot see above its own store. So each node that can have an image is
     * asked for the ID of this store, in the folder of the image and in the
     * folders around it.
     *
     * The cost: one look for each image, node and image folder of the node in
     * a pass, because StoreNodes keeps the answers. An image with a path that
     * can name the folder costs three looks in each check, never a kept one: a
     * disk can go and come back during the pass. When the folder is the whole
     * store, that is each image.
     *
     * @param string   $store   the store, a folder on the node
     * @param string   $id      its ID
     * @param string[] $rest    the names in the path of the folder in the store,
     *                          none when it is the whole store
     * @param bool     $isShown false when the store had this ID, and does not
     *                          show it now. Then only a folder with another ID
     *                          is surely another store
     *
     * @throws StoreUnread
     *
     * @return array|null as folderUser()
     */
    private function _userOutside(string $store, string $id, array $rest, bool $isShown = true): ?array
    {
        $unread = null;
        foreach ($this->_images as $image) {
            $folders = StorageNode::pathParts($image['stored']);
            $depths = $this->_depths($folders, $rest);
            foreach ([] === $depths ? [] : $image['nodes'] as $otherID) {
                foreach ($this->_roots[$otherID] ?? [] as $otherRoot) {
                    // A path in the store itself does not lead to its top.
                    if (!$isShown && $otherID === $this->_nodeID && $otherRoot === $this->_root) {
                        continue;
                    }
                    foreach ($depths as $depth => $isNamed) {
                        $folder = implode('/', array_merge([$otherRoot], array_slice($folders, 0, $depth)));
                        try {
                            $isStore = $isNamed
                                ? $this->_isStoreNamed($otherID, $otherRoot, $folder, $store, $id, $isShown)
                                : $this->_isStoreWhole($otherID, $otherRoot, $folder, $store, $id, $isShown);
                        } catch (StoreUnread $e) {
                            // Another image can give the answer.
                            $unread = $unread ?? $e;
                            continue;
                        }
                        if ($isStore) {
                            return self::_user($image);
                        }
                    }
                }
            }
        }
        if (null !== $unread) {
            throw $unread;
        }
        return null;
    }

    /**
     * How many names of an image path can lead to the top of a store => whether
     * the names after them name a folder that overlaps. With no name left, the
     * image has the whole store as its folder: that counts as named when the
     * whole store goes.
     *
     * @param string[] $folders the names in the image path
     * @param string[] $rest    as _userOutside()
     *
     * @return array<int, bool>
     */
    private function _depths(array $folders, array $rest): array
    {
        $path = StorageNode::plainPath(implode('/', $rest));
        $depths = [];
        for ($depth = 0; $depth < count($folders); $depth++) {
            if ([] === $rest || Image::isOverlap($path, StorageNode::plainPath(implode('/', array_slice($folders, $depth))))) {
                $depths[$depth] = true;
            }
        }
        if ([] === $folders || ($this->_isPreview && [] === $depths)) {
            return [];
        }
        $depths[count($folders)] = [] === $rest;
        return $depths;
    }

    /**
     * Whether a folder on a node is a store, when the path of an image in it
     * overlaps.
     *
     * @param int    $otherID   the node of the image
     * @param string $otherRoot its image folder
     * @param string $folder    the folder on that node
     * @param string $store     as _userOutside()
     * @param string $id        as _userOutside()
     * @param bool   $isShown   as _userOutside()
     *
     * @throws StoreUnread when nobody can tell
     *
     * @return bool
     */
    private function _isStoreNamed(int $otherID, string $otherRoot, string $folder, string $store, string $id, bool $isShown): bool
    {
        $isMounted = $this->_isMounted($otherID, $otherRoot);
        $have = StoreNodes::look($otherID, $folder, true);
        if ($id === $have) {
            return $this->_isSharedWith($otherID, $folder, $store, $id);
        }
        if (in_array($have, [null, StoreId::OTHER], true) || !$isMounted || !$this->_isMounted($otherID, $otherRoot)) {
            throw self::_unread($otherID, $folder);
        }
        if (!$isShown && !StoreId::isId($have)) {
            throw self::_unread($this->_nodeID, $store);
        }
        return false;
    }

    /**
     * Whether the folder of an image is a store. A node that is off, or a folder
     * that FOG cannot read, is only logged: it must not stop every delete. Each
     * other missing answer makes the delete wait, and so does a folder that
     * showed the ID and then goes silent. A folder with neither file of a store
     * is no store, also when the store does not show its ID: most images have
     * none.
     *
     * @param int    $otherID   the node of the image
     * @param string $otherRoot its image folder
     * @param string $folder    the folder of the image on that node
     * @param string $store     as _userOutside()
     * @param string $id        as _userOutside()
     * @param bool   $isShown   as _userOutside()
     *
     * @throws StoreUnread when nobody can tell
     *
     * @return bool
     */
    private function _isStoreWhole(int $otherID, string $otherRoot, string $folder, string $store, string $id, bool $isShown): bool
    {
        // From the top down: when a folder above hangs, FOG waits for it once,
        // and not for each image in it. A folder below it is not asked for then.
        StoreNodes::look($otherID, $otherRoot);
        $between = $otherRoot;
        foreach (array_slice(explode('/', ltrim(substr($folder, strlen($otherRoot)), '/')), 0, -1) as $name) {
            $between .= '/' . $name;
            StoreNodes::look($otherID, $between);
        }
        $have = StoreNodes::look($otherID, $folder, false, $why);
        if ($id === $have) {
            $live = StoreNodes::look($otherID, $folder, true);
            if ($id === $live) {
                return $this->_isSharedWith($otherID, $folder, $store, $id);
            }
            // It showed the ID of the store a moment ago, so it can be the store.
            if (null === $live) {
                throw self::_unread($otherID, $folder);
            }
        }
        // The reason of this null, not a new question: a hang can start or end
        // between two calls.
        if (null === $have && !in_array($why, [StoreNodes::OFF, StoreNodes::UNREADABLE], true)) {
            throw self::_unread($otherID, $folder);
        }
        if (!$isShown && in_array($have, [StoreId::NO_ID, StoreId::OTHER], true)) {
            throw self::_unread($this->_nodeID, $store);
        }
        if (in_array($have, [null, StoreId::OTHER], true)) {
            $this->_silent[] = [$otherID, StoreNodes::OFF === $why ? $otherRoot : $folder, $store];
        }
        return false;
    }

    /** Logs a folder of $_silent, for a delete that runs. */
    private function _logSilent(int $otherID, string $folder, string $store): void
    {
        self::_logOnce(serialize([$otherID, $folder, $this->_nodeID, $store]), function () use ($otherID, $folder, $store): string {
            return sprintf(
                _('The storage node %1$s does not say which image store is at %2$s. The delete in the image store %3$s on the storage node %4$s runs all the same. If an image at %2$s has that whole store as its folder, the image can lose its files. Check that the storage node %1$s is on and that FOG can read the folder.'),
                StoreNodes::name($otherID),
                $folder,
                $store,
                StoreNodes::name($this->_nodeID)
            );
        });
    }

    /**
     * Whether a folder on another node is a store on the node of the folder,
     * when both have the ID.
     *
     * @throws StoreUnread when nobody can tell
     */
    private function _isSharedWith(int $otherID, string $folder, string $store, string $id): bool
    {
        $isShared = $this->_shared($store, $id, [['node' => $otherID, 'path' => $folder]], $otherID, $folder)[0];
        if ($isShared instanceof StoreUnread) {
            throw $isShared;
        }
        return $isShared;
    }

    /**
     * Whether a folder on the node is one with each of these places, when they
     * have one ID. A node can mount a store under any name, and an ID can be
     * copied. A probe file tells the two apart: one file for all the places.
     *
     * "Another folder" counts only when both sides have the ID before and
     * after the probe. A disk that is not mounted does not show the file, and
     * that says nothing.
     *
     * @param string  $folder   the folder on the node of the folder
     * @param string  $id       the ID
     * @param array[] $places   each 'node' and 'path'
     * @param int     $copyID   with $copy the folder that possibly has a copied
     *                          ID, for _countFolder(). 0 for $folder itself
     * @param string  $copy     as $copyID
     *
     * @throws StoreUnread after PROBES folders
     *
     * @return array<int, bool|StoreUnread> for each key of $places. An error
     *                                      when nobody can tell
     */
    private function _shared(string $folder, string $id, array $places, int $copyID = 0, string $copy = ''): array
    {
        // Not json_encode(): it gives one text for each name that is not UTF-8.
        $keys = array_map(static function (array $place) use ($folder, $id): string {
            return serialize([$folder, $id, $place['node'], StorePlaces::spelled($place['path'])]);
        }, $places);
        $new = array_diff_key(array_combine($keys, $places), $this->_probed);
        if ([] !== $new) {
            $this->_countFolder($copyID ?: $this->_nodeID, $copyID ? $copy : $folder);
            $this->_probed += $this->_probe($folder, $id, $new);
        }
        return array_map(function (string $key) {
            return $this->_probed[$key];
        }, $keys);
    }

    /**
     * Counts a folder with an ID that needs more than a look, once in a check.
     *
     * @param int    $nodeID the node of the folder
     * @param string $folder the folder
     *
     * @throws StoreUnread after PROBES folders
     *
     * @return void
     */
    private function _countFolder(int $nodeID, string $folder): void
    {
        $this->_counted["$nodeID $folder"] = true;
        if (count($this->_counted) <= self::PROBES) {
            return;
        }
        throw new StoreUnread(
            sprintf(
                _('More than %1$d folders have the files of an image store, so FOG cannot check them all. One is %2$s on the storage node %3$s. In each folder that is no image store, delete the .fog-store-id file and the .mntcheck file.'),
                self::PROBES,
                $folder,
                StoreNodes::name($nodeID)
            ),
            $nodeID,
            StoreUnread::LIMIT
        );
    }

    /**
     * The work of _shared(), once for each pair.
     *
     * @param string  $folder as _shared()
     * @param string  $id     as _shared()
     * @param array[] $places as _shared()
     *
     * @throws StoreUnread when the node of the folder does not answer
     *
     * @return array<int|string, bool|StoreUnread> as _shared()
     */
    private function _probe(string $folder, string $id, array $places): array
    {
        $answers = $asked = [];
        foreach ($places as $key => $place) {
            // A preview writes no file, so it cannot tell.
            if ($this->_isPreview || $id !== StoreNodes::look($place['node'], $place['path'], true)) {
                $answers[$key] = $this->_unsure($folder, $place);
            } else {
                $asked[$key] = $place;
            }
        }
        if ([] === $asked) {
            return $answers;
        }
        list($seen, $isRefused) = $this->_ask($folder, $asked);
        $isSame = $id === StoreNodes::look($this->_nodeID, $folder, true);
        foreach ($asked as $key => $place) {
            $isSure = true === $seen[$key]
                || (false === $seen[$key] && $isSame && $id === StoreNodes::look($place['node'], $place['path'], true));
            $answers[$key] = $isSure ? $seen[$key] : $this->_unsure($folder, $place, isset($isRefused[$key]));
        }
        return $answers;
    }

    /**
     * Writes a probe file in a folder and looks for it in other folders. The
     * node that deletes gets the file: it needs write access for the delete
     * anyway. When it takes none, each other folder gets one.
     *
     * @param string  $folder the folder on the node of the folder
     * @param array[] $places each 'node' and 'path'
     *
     * @throws StoreUnread when the node of the folder does not answer
     *
     * @return array{array<int|string, bool|null>, array<int|string, true>} the
     *         answer for each key of $places, null when nobody can tell, and
     *         the keys where no side took a file
     */
    private function _ask(string $folder, array $places): array
    {
        $ssh = StoreNodes::session($this->_nodeID, $folder);
        if (null === $ssh) {
            throw self::_unread($this->_nodeID, $folder);
        }
        $others = [];
        foreach ($places as $key => $place) {
            $other = StoreNodes::session($place['node'], $place['path']);
            if (null !== $other) {
                $others[$key] = [$other, $place['path']];
            }
        }
        $isRefused = $isAlsoRefused = false;
        $seen = StoreId::sharedWith($ssh, $folder, $others, $isRefused);
        $refused = [];
        foreach ($isRefused ? $others : [] as $key => list($other, $path)) {
            $seen[$key] = StoreId::sharedWith($other, $path, [[$ssh, $folder]], $isAlsoRefused)[0];
            if ($isAlsoRefused) {
                $refused[$key] = true;
            }
        }
        return [$seen + array_fill_keys(array_keys($places), null), $refused];
    }

    /** The error for two folders with one ID, when nobody can tell whether they are one. */
    private function _unsure(string $folder, array $place, bool $isRefused = false): StoreUnread
    {
        // A node that is off is the first thing to look at.
        if (null === StoreNodes::session($place['node'], $place['path'])) {
            return self::_unread($place['node'], $place['path']);
        }
        return new StoreUnread(
            sprintf(
                $isRefused
                    ? _('FOG cannot write a file in %1$s on the storage node %2$s or in %3$s on the storage node %4$s, so it cannot tell whether they are one folder. Both have the same image store ID.')
                    : _('FOG cannot tell whether %1$s on the storage node %2$s and %3$s on the storage node %4$s are one folder: FOG knows both by the same image store ID. FOG checks this before a delete. Check that both disks are mounted. If they are two folders, delete the .fog-store-id file and the .fog-store-id.copy file in the one that is no image store.'),
                $folder,
                StoreNodes::name($this->_nodeID),
                $place['path'],
                StoreNodes::name($place['node'])
            ),
            $place['node'],
            StoreUnread::SAME_ID
        );
    }

    /**
     * Whether the image folder of a node shows its store now. On a disk that is
     * not mounted each folder in it is missing, and that says nothing.
     *
     * @param int    $nodeID the node
     * @param string $root   its image folder
     *
     * @return bool false also when nobody can tell
     */
    private function _isMounted(int $nodeID, string $root): bool
    {
        // An empty folder under a disk that is not mounted can look like a
        // store. For a delete of the old files of a move, only a record says
        // that FOG saw this one before (#3128).
        if ($this->_isMove && !isset($this->_recorded[$nodeID][StorePlaces::spelled($root)])) {
            return false;
        }
        $id = StoreNodes::look($nodeID, $root, true);
        return !in_array($id, [null, StoreId::NO_STORE], true) && !$this->_isOtherNow($nodeID, $root, $id);
    }

    /**
     * Whether FOG read an ID in a folder before, and it is not there now.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder
     * @param string $id     the answer of StoreId::look()
     *
     * @return bool
     */
    private function _isOtherNow(int $nodeID, string $folder, string $id): bool
    {
        return $id !== ($this->_recorded[$nodeID][StorePlaces::spelled($folder)] ?? $id);
    }

    /**
     * Each image with the nodes where it can have files: those of its groups
     * and those that it is assigned to, disabled ones too. An image with no
     * group is on the lowest one, as in StorageNode::itemsAt(). One in Recently
     * Deleted has the groups that a restore gives it.
     *
     * @param int   $exceptImageID a live image that is left out
     * @param array $binNeeds      as RecycleBin::itemNeedingAt()
     *
     * @throws \Exception
     *
     * @return array[] each 'id', 'name', 'path' (as plainPath()), 'stored',
     *                 'nodes' (IDs) and 'deleted'
     */
    private static function _readImages(int $exceptImageID, array &$binNeeds, ?array $movedPlacement = null): array
    {
        $live = static function () use ($exceptImageID): array {
            $images = [];
            foreach (self::_rows('SELECT `imageID`, `imageName`, `imagePath` FROM `images`') as list($id, $name, $path)) {
                if ((int)$id !== $exceptImageID) {
                    $images['live ' . $id] = [
                        'id' => (int)$id, 'name' => (string)$name, 'path' => StorageNode::plainPath((string)$path),
                        'stored' => (string)$path, 'deleted' => false
                    ];
                }
            }
            return $images;
        };
        $images = $live();
        foreach (RecycleBin::images($binNeeds) as $need) {
            $images['deleted ' . $need['id']] = $need + ['deleted' => true];
        }
        // Again: a restore between the two reads is in neither.
        $images += $live();
        $groups = $assigned = $nodes = [];
        foreach (self::_rows('SELECT `igaImageID`, `igaStorageGroupID` FROM `imageGroupAssoc`') as list($id, $groupID)) {
            $groups[(int)$id][] = (int)$groupID;
        }
        foreach (self::_rows('SELECT `ionImageID`, `ionNodeID` FROM `imageOnNode`') as list($id, $nodeID)) {
            $assigned[(int)$id][] = (int)$nodeID;
        }
        foreach (self::_rows('SELECT `ngmGroupID`, `ngmID` FROM `nfsGroupMembers`') as list($groupID, $nodeID)) {
            $nodes[(int)$groupID][] = (int)$nodeID;
        }
        $known = array_map('intval', array_column(self::_rows('SELECT `ngID` FROM `nfsGroups` ORDER BY `ngID`'), 0));
        foreach ($images as &$image) {
            $of = $image['deleted'] ? $image['groups'] : ($groups[$image['id']] ?? []);
            $of = array_intersect($known, $of) ?: array_slice($known, 0, 1);
            $image['nodes'] = array_unique(array_merge(
                $image['deleted'] ? [] : ($assigned[$image['id']] ?? []),
                ...array_values(array_intersect_key($nodes, array_flip($of)))
            ));
            if (null !== $movedPlacement && !$image['deleted'] && $image['id'] === $movedPlacement['imageID']) {
                $image['nodes'] = array_values(array_diff($image['nodes'], [$movedPlacement['nodeID']]));
            }
        }
        unset($image);
        return $images;
    }

    /** The answer for an image, in the shape of StoragePaths::folderNeededBy(). */
    private static function _user(array $image): array
    {
        return ['id' => $image['id'], 'name' => $image['name'], 'deleted' => $image['deleted'], 'retry' => false];
    }

    /** The answer for a store in the folder, or for a folder that is too large to look through. */
    private static function _store(int $nodeID, string $path, bool $isLimit = false): array
    {
        return ['id' => $nodeID, 'name' => StoreNodes::name($nodeID), 'deleted' => false, 'store' => $path, 'retry' => !$isLimit]
            + ($isLimit ? ['limit' => true] : []);
    }

    /** The error for a node that does not say what a folder is. */
    private static function _unread(int $nodeID, string $folder): StoreUnread
    {
        $hung = StoreNodes::hungFolder($nodeID, $folder);
        if ('' === $hung) {
            return new StoreUnread(
                sprintf(
                    _('The storage node %s does not answer, so FOG cannot tell whether an image still needs this folder. FOG asks it again later. Check that the node works and that its SSH server answers.'),
                    StoreNodes::name($nodeID)
                ),
                $nodeID
            );
        }
        return new StoreUnread(
            sprintf(
                null === $hung
                    ? _('FOG cannot read which image store is at %1$s on the storage node %2$s, so an image can still need this folder. Check that the node is on, that its disk is mounted and that FOG can read that folder.')
                    : _('The folder %1$s on the storage node %2$s does not answer, so FOG cannot tell whether an image still needs this folder. FOG asks for it again later. Check that its disk or its network share answers.'),
                $hung ?? ('' === $folder ? '/' : $folder),
                StoreNodes::name($nodeID)
            ),
            $nodeID
        );
    }

    /** The last folder name of a path, as plainPath() compares, '' for "/". */
    private static function _lastName(string $path): string
    {
        $parts = explode('/', StorageNode::plainPath($path));
        return (string)end($parts);
    }

    /** Logs an ID that names no store there: a deleted node leaves its ID on the disk. */
    private static function _logUnknown(int $nodeID, string $folder): void
    {
        self::_logOnce("$nodeID $folder", static function () use ($nodeID, $folder): string {
            return sprintf(
                _('The folder %1$s on the storage node %2$s has the ID of an image store in its .fog-store-id file, but FOG knows no such store there. The ID does not stop a delete.'),
                $folder,
                StoreNodes::name($nodeID)
            );
        });
    }

    /**
     * Logs a line once in a pass. Not logFaultOnce(): that reads the end of the
     * log at each call, and this is called for each image.
     *
     * @param string   $key  what names the line
     * @param callable $line gives the line, only when it is written
     *
     * @return void
     */
    private static function _logOnce(string $key, callable $line): void
    {
        if (!isset(self::$_logged[$key])) {
            self::$_logged[$key] = true;
            self::logFault($line());
        }
    }

    /**
     * Reads rows.
     *
     * @param string $sql the statement
     *
     * @return array[]
     */
    private static function _rows(string $sql): array
    {
        return self::$DB->link()->query($sql)->fetchAll(\PDO::FETCH_NUM);
    }
}
