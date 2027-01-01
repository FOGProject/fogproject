<?php
/**
 * Node-local image storage paths (#3128).
 *
 * PHP version 7.4+
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Db\DatabaseManager;
use FOG\Exception\DeployRefused;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\User;
use FOG\Managers\ImageRestoreManager;
use FOG\Net\NetworkScopes;
use FOG\Net\UploadToken;
use FOG\Router\HTTPResponseCodes;
use FOG\Service\ImagePull;
use FOG\Service\NodeWrites;

class StoragePaths extends FOGBase
{
    /** @var array<string, true> The refusals that screenText() logged in this request. */
    private static $logged = [];

    /**
     * The path of a storage pool. It is the pattern of
     * _storagePoolPlanLineValid() in lib/common/functions.sh: the installer
     * exports no other folder. A folder named . or .. is refused separately.
     *
     * @var string
     */
    const POOL_PATH = '~^/(?:[A-Za-z0-9._ -]+/)*[A-Za-z0-9._ -]+$~D';
    /**
     * For how many seconds a recorded "not mounted" of another node refuses a
     * deploy.
     *
     * @var int
     */
    const FACTS_AGE = 600;
    /**
     * The order of selections(): the masters first.
     *
     * @var string
     */
    private const MASTERS_FIRST = 'ORDER BY n.ngmIsMasterNode DESC, n.ngmID';
    /**
     * The answer of lockPlaces() before the first save of asOneChange().
     *
     * @var array|null
     */
    private static $_before = null;
    /**
     * The configured pool aliases on some nodes, including disabled pools.
     *
     * @param int[] $nodeIDs The storage node IDs.
     * @return string[] The FTP paths.
     */
    public static function ftpPathsForNodes(array $nodeIDs): array
    {
        if (!$nodeIDs) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($nodeIDs), '?'));
        $query = self::statement('SELECT snpFtpPath FROM storageNodePaths WHERE snpNodeID IN (' . $marks . ')', $nodeIDs);
        return array_map('strval', $query->fetchAll(\PDO::FETCH_COLUMN));
    }
    /**
     * Resolve storage for an image and a node the caller already selected.
     *
     * @param bool $checkLocalMount Verify the additional pool UUID on its owning node.
     * @return array{path: string, ftppath: string} Image root and FTP/SFTP alias.
     * @throws \RuntimeException If the assigned path cannot be used.
     */
    public static function resolve(Image $image, StorageNode $node, bool $checkLocalMount = false): array
    {
        $placement = self::placement($image, $node, $checkLocalMount);
        return ['path' => $placement['path'], 'ftppath' => $placement['ftppath']];
    }

    /**
     * Resolve the paths and whether the caller must check a managed mount. The
     * UUID is the recorded one of a pool, null in the node's own folder.
     *
     * @return array{path: string, ftppath: string, managed: bool, uuid: ?string}
     */
    public static function placement(Image $image, StorageNode $node, bool $checkLocalMount = false): array
    {
        $placement = self::resolvedPlacement($image, $node, $checkLocalMount);
        unset($placement['capturePool']);
        return $placement;
    }

    /**
     * A refusal that names a path or a storage node. Its previous exception has
     * the text without the name, which screenText() gives to a computer and to
     * a user who may not see the storage node.
     */
    private static function pathProblem(string $text, string $name, string $short): \RuntimeException
    {
        return new \RuntimeException(sprintf($text, $name), 0, new \RuntimeException($short));
    }

    /**
     * The text of a refusal of resolve(), placement(), capturePlacement() or
     * archiveStore() for the screen. A computer with no signed-in user (#4172),
     * and a user who may not see the storage node (#4423), read no path. The
     * fault log then has the full text.
     */
    public static function screenText(\RuntimeException $e, StorageNode $node): string
    {
        $short = self::shortText($e);
        if (null === $short || self::canReadPath((int)$node->get('id'))) {
            return $e->getMessage();
        }
        self::$logged[$e->getMessage()] = true;
        self::logFaultOnce(sprintf(
            '%s was refused. Storage node %s: %s',
            self::isComputer() ? 'A computer' : 'A user',
            $node->get('name'),
            $e->getMessage()
        ));
        return $short;
    }

    /** The text of a refusal without its path or name, null when it has none. */
    public static function shortText(\Throwable $e): ?string
    {
        $short = $e->getPrevious();
        return $short instanceof \RuntimeException && !$short instanceof \PDOException ? $short->getMessage() : null;
    }

    /** Did screenText() log this refusal in this request? */
    public static function isLogged(\Throwable $e): bool
    {
        return isset(self::$logged[$e->getMessage()]);
    }

    /** Can the reader of a refusal see a path of this storage node? A service can. */
    public static function canReadPath(int $nodeID): bool
    {
        return !self::isComputer() && self::canName($nodeID);
    }

    /** Is this a web request with no signed-in user, such as a boot? */
    private static function isComputer(): bool
    {
        return isset($_SERVER['REQUEST_METHOD']) && !(self::$FOGUser instanceof User && self::$FOGUser->isValid());
    }

    /** The task stores a pool ID only when capture uses roots besides the legacy ones. */
    public static function capturePlacement(Image $image, StorageNode $node): ?int
    {
        return self::resolvedPlacement($image, $node, false)['capturePool'];
    }

    /** @return array{path: string, ftppath: string, managed: bool, uuid: ?string, capturePool: ?int} */
    private static function resolvedPlacement(Image $image, StorageNode $node, bool $checkLocalMount): array
    {
        if (SyncPathRules::isPoolAliasPath((string)$image->get('path'))) {
            throw new \RuntimeException(_('The image path uses the reserved NFS pool alias folder.'));
        }
        $row = self::selection((int)$image->get('id'), (int)$node->get('id'));
        if (!$row) {
            throw new \RuntimeException(_('Storage node does not exist.'));
        }
        $pool = self::selectedPool($row);
        if ('pool' === $pool) {
            if ((int)$row['moving']) {
                throw new \RuntimeException(_('The image is being moved on this storage node.'));
            }
            if (!(int)$row['isExternal'] && !(int)$row['poolEnabled'] && '' !== (string)$row['poolPath']) {
                throw self::pathProblem(_('The storage pool %s is turned off.'), (string)$row['poolPath'], _('The storage pool of the image is turned off.'));
            }
            if ((int)$row['isExternal'] || '' === (string)$row['poolPath']) {
                throw self::pathProblem(
                    _('Assigned storage path %s is unavailable on this node.'),
                    (string)($row['poolPath'] ?? $row['poolID']),
                    _('The storage path of the image is unavailable.')
                );
            }
        } elseif ('default' === $pool && !(int)$row['defaultEnabled'] && '' !== (string)$row['defaultPath']) {
            throw self::pathProblem(_('The storage pool %s is turned off.'), (string)$row['defaultPath'], _('The storage pool of the image is turned off.'));
        } elseif ('' === (string)$row[$pool . 'Path']) {
            throw new \RuntimeException(sprintf(_('Default storage path %s is unavailable.'), (string)$row[$pool . 'Path']));
        }

        $path = (string)$row[$pool . 'Path'];
        $ftpPath = (string)$row[$pool . 'FtpPath'];
        $uuid = $row[$pool . 'Uuid'] ?? null;
        $legacy = self::isOwnRow($row, $pool);
        // The node's own folder works as a link, with no UUID and with no
        // .mntcheck, also when a change of the default gave its images a
        // record (#3995).
        $managed = !$legacy && self::isManaged($row, $pool);
        if ($checkLocalMount && $managed) {
            $root = rtrim($path, '/');
            if (realpath($root) !== $root) {
                throw self::pathProblem(_('Storage path %s is unavailable'), $path, _('The storage path of the image is unavailable.'));
            }
            if (null === $uuid) {
                throw self::pathProblem(_('No filesystem UUID recorded for storage path %s'), $path, _('The storage path of the image is unavailable.'));
            }
        }
        if ($checkLocalMount && ($managed || 'pool' === $pool)) {
            self::assertFilesystem($path, $uuid);
        }
        return [
            'path' => $path,
            'ftppath' => $ftpPath,
            'managed' => $managed,
            'uuid' => '' === (string)$uuid || self::isOwnFolder($ftpPath, (string)$row['legacyFtpPath']) ? null : (string)$uuid,
            'capturePool' => $legacy ? null : (int)$row[$pool . 'ID'],
        ];
    }

    /**
     * The SFTP root that is set for an image on a node, also when the image
     * moves or its pool is off. A caller that writes there asks resolve().
     *
     * @return string empty when the data gives none
     *
     * @throws \PDOException when the read fails
     */
    public static function configuredFtpRoot(int $imageID, int $nodeID): string
    {
        $row = self::selection($imageID, $nodeID);
        return $row ? (string)$row[self::selectedPool($row) . 'FtpPath'] : '';
    }

    /** Save the original group members and their selected stores before the image is removed. */
    public static function bindDeleteTargets(int $queueID, int $imageID, int $groupID): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('File delete targets must be recorded on the main server'));
        }
        $nodes = self::statement(
            'SELECT ngmID FROM nfsGroupMembers WHERE ngmGroupID = ? ORDER BY ngmID FOR UPDATE',
            [$groupID]
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($nodes as $nodeID) {
            $row = self::selection($imageID, (int)$nodeID);
            if (!$row) {
                throw new \RuntimeException(_('Storage node does not exist.'));
            }
            $pool = self::selectedPool($row);
            $root = (string)$row[$pool . 'FtpPath'];
            $legacy = rtrim($root, '/') === rtrim((string)$row['legacyFtpPath'], '/');
            if (!$legacy && ('' === $root || '' === (string)$row[$pool . 'Uuid'])) {
                throw new \RuntimeException(_('The image storage pool has no recorded filesystem identity.'));
            }
            self::statement(
                'INSERT INTO fileDeleteTargets (fdtQueueID, fdtNodeID, fdtPoolID, fdtUUID, fdtRoot) VALUES (?, ?, ?, ?, ?)',
                [$queueID, $nodeID, $legacy ? null : $row[$pool . 'ID'], $legacy ? null : $row[$pool . 'Uuid'], $root]
            );
        }
    }

    /**
     * Check whether the recorded target still has the same configured identity.
     *
     * @param object $node  The storage node: id and name.
     * @param string $image The image path, for the text of a refusal.
     */
    public static function deleteTargetPath(object $node, string $image, ?int $poolID, string $ftp, ?string $uuid): string
    {
        $row = self::statement(
            'SELECT n.ngmFTPPath AS legacy, n.ngmIsExternal AS external,'
            . ' p.snpPath AS path, p.snpFtpPath AS ftp, p.snpFilesystemUUID AS uuid'
            . ' FROM nfsGroupMembers n LEFT JOIN storageNodePaths p ON p.snpNodeID = n.ngmID AND p.snpID = ?'
            . ' WHERE n.ngmID = ?',
            [$poolID, (int)$node->id]
        )->fetch(\PDO::FETCH_ASSOC);
        if ($row && null === $poolID && rtrim((string)$row['legacy'], '/') === rtrim($ftp, '/')) {
            return '';
        }
        if ($row && null !== $poolID && !(int)$row['external'] && '' !== (string)$row['path']
            && rtrim((string)$row['ftp'], '/') === rtrim($ftp, '/') && null !== $uuid && (string)$row['uuid'] === $uuid
        ) {
            return rtrim((string)$row['path'], '/');
        }
        throw new \RuntimeException(sprintf(
            _('Not deleting image folder %1$s on %2$s: the storage folder %3$s of the queued delete now has another path or filesystem UUID in the settings of the node. Will retry on the next cycle. You can cancel the queued delete in Task Management.'),
            $image,
            $node->name,
            $ftp
        ));
    }

    /**
     * The image that keeps a folder in a pool from a queued delete: one with
     * the path, in the group of the queued row, or in the group of or placed on
     * any storage node record of the machine. It counts wherever its pool is, for a
     * deleted folder cannot come back and the settings cannot prove that its
     * files are elsewhere: a default can change after a capture, and two names
     * can be one folder.
     *
     * @param object   $node          The node record: id, ip, storagegroupID, ftppath.
     * @param string   $path          The image path of the folder.
     * @param string[] $names         The names of the pool: its path and FTP path.
     * @param int      $exceptImageID An image that does not count, 0 for none.
     * @param array{imageID: int, nodeID: int, poolID: int}|null $movedPlacement
     *        The verified destination binding from a Current move cleanup.
     *
     * @return array{id: int, name: string, retry: bool}|null retry is true when
     *         the image is not known to be in this pool, so its use can end
     */
    public static function poolFolderUser(
        object $node,
        string $path,
        array $names,
        int $exceptImageID,
        ?array $movedPlacement = null
    ): ?array {
        $folder = StorageNode::plainPath($path);
        $unsure = null;
        $movedImageID = null;
        if (null !== $movedPlacement && self::moveCleanupMatches((int)$node->id, $names, $movedPlacement)) {
            $movedImageID = $movedPlacement['imageID'];
        }
        foreach (self::nodesAt($node) as $nodeID => $record) {
            $images = self::placedImages((int)$nodeID);
            $groups = [(int)$record['group']];
            if ($nodeID === (int)$node->id) {
                $groups[] = (int)$node->storagegroupID;
            }
            foreach (array_unique($groups) as $groupID) {
                $images = array_merge($images, StorageNode::itemsAt('image', $groupID, (string)$node->ip, (string)$node->ftppath, false));
            }
            foreach ($images as $image) {
                if ((null === $movedPlacement && $image['id'] === $exceptImageID)
                    || ($nodeID === (int)$node->id && $image['id'] === $movedImageID && $image['path'] === $folder)
                    || 0 !== strpos($image['path'] . '/', $folder . '/')
                ) {
                    continue;
                }
                $user = ['id' => $image['id'], 'name' => $image['name'], 'retry' => false];
                if (self::shareRoot(self::configuredRoots($image['id'], (int)$nodeID), $names)) {
                    return $user;
                }
                $unsure = $unsure ?? ['retry' => true] + $user;
            }
        }
        return $unsure;
    }

    /** A cleanup exemption belongs only to a still-confirmed destination binding. */
    public static function moveCleanupMatches(int $nodeID, array $names, array $move): bool
    {
        if ($nodeID !== $move['nodeID']) {
            return false;
        }
        $row = self::selection($move['imageID'], $nodeID);
        if (!$row || (int)$row['moving'] || (int)$row['isExternal'] || !(int)$row['poolEnabled']
            || (int)$row['poolID'] !== $move['poolID'] || $row['poolPath'] === null || $row['poolFtpPath'] === null
            || $row['poolPath'] === '' || $row['poolFtpPath'] === ''
        ) {
            return false;
        }
        foreach ($names as $name) {
            if (self::overlaps($row['poolPath'], $name) || self::overlaps($row['poolFtpPath'], $name)) {
                return false;
            }
        }
        return true;
    }

    /** Does this node have an additional pool chosen for this image, usable or not? */
    public static function isAssigned(int $imageID, int $nodeID): bool
    {
        $row = self::selection($imageID, $nodeID);
        return $row && 'pool' === self::selectedPool($row) && !self::isOwnRow($row, 'pool');
    }

    /**
     * The names of an image's configured root on a node: the path and the FTP
     * alias. One folder can have both names, so an owner is compared on both.
     * The assignment still owns its files when its pool is unavailable.
     *
     * @return string[] empty when old or incomplete data gives no root, and
     *                  for an image that moves: it can have files on two roots
     */
    private static function configuredRoots(int $imageID, int $nodeID): array
    {
        $row = self::selection($imageID, $nodeID);
        if (!$row || (int)$row['moving']) {
            return [];
        }
        $pool = self::selectedPool($row);
        return array_values(array_diff([(string)$row[$pool . 'Path'], (string)$row[$pool . 'FtpPath']], ['']));
    }
    /** Do two lists of root names have one folder in common? */
    private static function shareRoot(array $one, array $two): bool
    {
        $plain = [StorageNode::class, 'plainPath'];
        return [] !== array_intersect(array_map($plain, $one), array_map($plain, $two));
    }
    /**
     * The storage nodes at the address of a node. One machine can have a
     * record by name and one by address, or two addresses
     * (StorageNode::sameMachine(), #3882).
     *
     * @return array<int, array<string, mixed>> by node ID
     */
    private static function nodesAt(object $target): array
    {
        $address = self::addressOf((int)$target->id, (string)($target->name ?? ''), (string)$target->ip);
        $nodes = [];
        foreach (self::records($target) as $nodeID => $row) {
            if ($nodeID === (int)$target->id
                || $address === self::addressOf($nodeID, (string)$row['name'], (string)$row['host'])
                || true === self::sameMachine((string)$target->ip, (string)$row['host'], true)
            ) {
                $nodes[$nodeID] = $row;
            }
        }
        return $nodes;
    }
    /**
     * Every storage node record. The one of $target is there also when its row
     * is gone.
     *
     * @return array<int, array<string, mixed>> by node ID
     */
    private static function records(object $target): array
    {
        $nodes = [(int)$target->id => [
            'group' => (int)$target->storagegroupID, 'path' => '', 'ftpPath' => (string)$target->ftppath,
            'host' => (string)$target->ip, 'name' => (string)($target->name ?? '')
        ]];
        $rows = self::statement(
            'SELECT ngmID, ngmGroupID AS `group`, ngmRootPath AS path, ngmFTPPath AS ftpPath,'
            . ' ngmSnapinPath AS snapinPath, ngmHostname AS host, ngmMemberName AS name FROM nfsGroupMembers'
        )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        foreach ($rows as $nodeID => $row) {
            $nodes[(int)$nodeID] = $row;
        }
        return $nodes;
    }
    /**
     * StorageNode::sameMachine(), with "nobody can tell" kept for 5 minutes: a
     * name that does not resolve can take seconds each time. A delete asks the
     * rest each time. A pull asks often, so with $keep every answer is kept, as
     * resolveHostname() keeps an address.
     */
    private static function sameMachine(string $one, string $two, bool $keep = false): ?bool
    {
        static $known = [];
        if (0 === strcasecmp(self::canonicalIP($one), self::canonicalIP($two))) {
            return true;
        }
        $key = $one . '|' . $two;
        list($same, $until) = $known[$key] ?? [null, 0];
        if ($until > time() && ($keep || null === $same)) {
            return $same;
        }
        $same = StorageNode::sameMachine($one, $two);
        $known[$key] = [$same, time() + 300];
        return $same;
    }
    /**
     * The address of a storage node, as resolveHostname() gives it. A name that
     * does not resolve can hide that two records are one machine, so the log
     * names the record: once, until the name resolves again.
     */
    private static function addressOf(int $nodeID, string $name, string $host): string
    {
        static $logged = [];
        $address = (string)self::resolveHostname($host, 300);
        if ('' === $address || filter_var($address, FILTER_VALIDATE_IP)) {
            unset($logged[$nodeID]);
        } elseif ($host !== ($logged[$nodeID] ?? null)) {
            $logged[$nodeID] = $host;
            self::logFault(sprintf(
                'The host name %1$s of the storage node %2$s (id %3$d) does not resolve, so FOG cannot tell whether another storage node is the same machine',
                $host,
                $name,
                $nodeID
            ));
        }
        return $address;
    }
    /**
     * Where an image in Recently Deleted can have files that a pull or a push
     * into $root would replace, for Image::deletedImageRefusal(). Its pool assignment is
     * gone with its row, so every group with a pool or a node path at this root
     * counts.
     *
     * @param object $target  The node record.
     * @param string $root    The root that is written to.
     * @param int    $imageID The image that is written.
     *
     * @return array rows of [group ID, address, root]
     */
    public static function deletedPlaces(object $target, string $root, int $imageID): array
    {
        $names = array_unique(array_merge([$root], self::configuredRoots($imageID, (int)$target->id)));
        $groups = [(int)$target->storagegroupID];
        $nodes = self::nodesAt($target);
        $pools = self::statement(
            'SELECT snpNodeID, snpPath, snpFtpPath FROM storageNodePaths WHERE snpNodeID IN ('
            . implode(',', array_keys($nodes)) . ')'
        )->fetchAll(\PDO::FETCH_NUM);
        foreach ($nodes as $nodeID => $node) {
            $pools[] = [$nodeID, $node['path'], $node['ftpPath']];
        }
        foreach ($pools as list($nodeID, $path, $ftpPath)) {
            if (self::shareRoot(array_diff([(string)$path, (string)$ftpPath], ['']), $names)) {
                $groups[] = (int)$nodes[(int)$nodeID]['group'];
            }
        }
        $places = [];
        foreach (array_unique($groups) as $group) {
            foreach ($names as $name) {
                $places[] = [$group, (string)$target->ip, $name];
            }
        }
        return $places;
    }
    /**
     * deletedPlaces() for a snapin: every group with a node record of the same
     * machine at the same snapin path. StorageNode::groupsAt() compares the
     * address as it is written, and one record can have a name (#3834).
     *
     * @param object $target The node record.
     *
     * @return array rows of [group ID, address, snapin path]
     */
    public static function snapinPlaces(object $target): array
    {
        $path = StorageNode::plainPath((string)$target->snapinpath);
        $groups = [(int)$target->storagegroupID];
        foreach (self::nodesAt($target) as $node) {
            if ($path === StorageNode::plainPath((string)($node['snapinPath'] ?? ''))) {
                $groups[] = (int)$node['group'];
            }
        }
        return array_map(static function (int $group) use ($target): array {
            return [$group, (string)$target->ip, (string)$target->snapinpath];
        }, array_values(array_unique($groups)));
    }

    /**
     * The legacy root is selected when there is no explicit or configured
     * default pool. An external node has no pools, so there a record for its own
     * folder is the legacy root too.
     */
    private static function selectedPool(array $row): string
    {
        $isExternal = (bool)(int)$row['isExternal'];
        if (null !== $row['imageID'] && !($isExternal && !(int)$row['moving'] && self::isOwnRow($row, 'pool'))) {
            return 'pool';
        }
        return $isExternal || null === $row['defaultPath'] ? 'legacy' : 'default';
    }

    /** Does a selection have both paths of its node, so that it is the node's own folder? */
    private static function isOwnRow(array $row, string $pool): bool
    {
        return self::isOwnPair($row[$pool . 'Path'], $row[$pool . 'FtpPath'], $row['legacyPath'], $row['legacyFtpPath']);
    }

    /** A pool explicitly assigned to an image is managed also when it has only one of the two paths of the node. */
    private static function isManaged(array $row, string $pool): bool
    {
        return 'pool' === $pool || rtrim((string)$row[$pool . 'Path'], '/') !== rtrim((string)$row['legacyPath'], '/');
    }

    /**
     * Live images at or under a folder on this node and collocated nodes.
     *
     * @param object $target  The node record.
     * @param string $root    The root that is written to.
     * @param string $folder  The image path of the folder.
     * @param int    $exclude The image that is written, which is not listed.
     *
     * @return array<int, array{id: int, name: string, path: string}>
     */
    public static function imagesAtRoot(object $target, string $root, string $folder, int $exclude): array
    {
        $found = [];
        $names = array_merge([$root], self::configuredRoots($exclude, (int)$target->id));
        $folder = StorageNode::plainPath($folder);
        foreach (self::nodesAt($target) as $nodeID => $node) {
            // An image can have files on a node that is not in its group.
            $images = StorageNode::itemsAt('image', (int)$node['group'], (string)$target->ip, $root, false);
            foreach (array_merge($images, self::placedImages((int)$nodeID)) as $image) {
                if ($image['id'] === $exclude || isset($found[$image['id']])
                    || 0 !== strpos($image['path'] . '/', $folder . '/')
                ) {
                    continue;
                }
                $other = self::configuredRoots($image['id'], (int)$nodeID);
                // Old or incomplete data cannot establish that the other image is elsewhere.
                if (!$other || self::shareRoot($other, $names)) {
                    $found[$image['id']] = $image;
                }
            }
        }
        return array_values($found);
    }

    /**
     * The images that are assigned to a pool of a node, also when the node is
     * not in their group.
     *
     * @return array<int, array{id: int, name: string, path: string}>
     */
    private static function placedImages(int $nodeID): array
    {
        $rows = self::statement(
            'SELECT imageID, imageName, imagePath FROM images JOIN imageOnNode ON ionImageID = imageID WHERE ionNodeID = ?',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_NUM);
        return array_map(static function (array $row): array {
            return ['id' => (int)$row[0], 'name' => (string)$row[1], 'path' => StorageNode::plainPath((string)$row[2])];
        }, $rows);
    }

    /**
     * Who else needs a folder on the machine of a node, through any of its
     * storage node records and pools (#3643). Two records can name one disk:
     * one store can be inside the other one, or a record can have another name
     * of the machine. A disabled record or pool counts too: its files are there.
     * A record that needs the folder, and that nobody can place on this machine
     * or another one, refuses it: this throws (#3882).
     *
     * A store has two names: its root path and its FTP path. They differ when
     * the FTP user is chrooted, or for a link or a bind mount. FOG cannot tell
     * which one, so each name of the folder is compared with both names of
     * another store. A chrooted node can so keep a folder that nothing needs.
     * An empty path is no name.
     *
     * Image::folderUsedAt() and RecycleBin::itemNeedingAt() answer for the
     * group and the store of $node itself, and for a kept copy with the ID of
     * an image. Ask them too.
     *
     * With $capture the question is whether a capture may replace the folder
     * (#3890), and the rules differ. $exceptImageID does not turn them on: a
     * delete has one too, and must keep every rule of a delete.
     * - A live image in a store with the same path as $root does not count,
     *   unless $isBack says so: two images may share one folder there. The
     *   capture looks on the disk for one inside. An image in Recently Deleted
     *   counts there as in any store: a restore of it needs its files. For the
     *   group of $node the capture asks Image::deletedImageRefusal().
     * - In a store with another path, what storeUses() finds counts too.
     * - An entry in Recently Deleted whose folder nobody knows refuses nothing.
     *
     * Limits: it compares text, so a store behind a symbolic link is not found.
     * And an image that is not in the group of a store can have its files there.
     *
     * @param object $node          The node record: id, ip, storagegroupID, ftppath.
     * @param string $root          The image store of the folder.
     * @param string $path          The folder, relative to $root.
     * @param int    $exceptImageID An image that does not count, 0 for none.
     * @param array  $binNeeds      as RecycleBin::itemNeedingAt()
     * @param bool   $kept          false to ask only for the folder itself, as
     *                              for Image::folderUsedAt()
     * @param bool   $capture       true for a capture of $exceptImageID into the
     *                              folder. Never for a delete
     * @param callable|null $isBack with $capture: gets the ID of a live image
     *                              with this path that does not count, for its
     *                              store has the same path or its files are in
     *                              another pool. It answers true for one that
     *                              counts, such as after a restore: its pool
     *                              assignment is lost then
     *
     * @throws \DomainException When nobody can tell whether a record that needs
     *                          the folder is this machine. Its code is the ID
     *                          of that record.
     * @throws \Exception       When a read fails. Each time the caller keeps
     *                          the folder.
     *
     * @return array|null ['id', 'name', 'deleted' => bool, true for an image
     *                    in Recently Deleted]. For an image store in the folder,
     *                    or one that uses it (storeUses()), the ID and the name
     *                    are those of its node, and 'store' is its path. 'retry'
     *                    is true when the use can end: for a store, and for an
     *                    image that moves or whose pool is not known
     */
    public static function folderNeededBy(
        object $node,
        string $root,
        string $path,
        int $exceptImageID,
        array &$binNeeds,
        bool $kept = true,
        bool $capture = false,
        ?callable $isBack = null
    ): ?array {
        $plain = [StorageNode::class, 'plainPath'];
        $nodes = self::records($node);
        $machines = [(int)$node->id => true];
        $isSame = static function (int $nodeID) use ($node, $nodes, &$machines): ?bool {
            if (!array_key_exists($nodeID, $machines)) {
                $machines[$nodeID] = self::sameMachine((string)$node->ip, (string)$nodes[$nodeID]['host']);
            }
            return $machines[$nodeID];
        };
        // Asked for a record that needs the folder.
        $unsure = null;
        $isHere = static function (int $nodeID) use ($isSame, &$unsure): bool {
            $same = $isSame($nodeID);
            if (null === $same) {
                $unsure = $unsure ?? $nodeID;
            }
            return true === $same;
        };
        $isAddress = static function (string $host): bool {
            return false !== filter_var(self::canonicalIP($host), FILTER_VALIDATE_IP);
        };
        // Each with its node, FTP path and root path.
        $stores = self::statement(
            'SELECT snpNodeID, snpFtpPath, snpPath FROM storageNodePaths WHERE snpNodeID IN (' . implode(',', array_keys($nodes)) . ')'
        )->fetchAll(\PDO::FETCH_NUM);
        foreach ($nodes as $nodeID => $record) {
            $stores[] = [$nodeID, $record['ftpPath'], $record['path']];
        }
        $isOwn = static function (int $nodeID, string $ftpPath) use ($node, $root, $plain): bool {
            return $nodeID === (int)$node->id && '' !== trim($ftpPath) && $plain($ftpPath) === $plain($root);
        };
        // The FTP name of the folder, and its root names. Each by the name of
        // the store that it is in.
        $folders = [$plain($root) => $plain($root . '/' . $path)];
        foreach ($stores as list($nodeID, $ftpPath, $rootPath)) {
            if ($isOwn((int)$nodeID, (string)$ftpPath) && '' !== trim((string)$rootPath)) {
                $folders[$plain($rootPath)] = $plain($rootPath . '/' . $path);
            }
        }
        $around = [];
        foreach ($stores as list($nodeID, $ftpPath, $rootPath)) {
            // '/' is a name. An empty path is none.
            $names = array_filter([(string)$ftpPath, (string)$rootPath], static function (string $name): bool {
                return '' !== trim($name);
            });
            foreach ($names as $name) {
                $store = $plain($name);
                foreach ($folders as $own => $folder) {
                    if (0 === strpos($store . '/', $folder . '/')) {
                        if (!$isHere((int)$nodeID)) {
                            continue;
                        }
                        return [
                            'id' => (int)$nodeID, 'name' => (string)$nodes[$nodeID]['name'], 'deleted' => false,
                            'store' => rtrim($name, '/'), 'retry' => true
                        ];
                    }
                    if ('' === $store || 0 === strpos($folder, $store . '/')) {
                        $inner = ltrim(substr($folder, strlen($store)), '/');
                        $isShared = $capture && isset($folders[$store]);
                        // Image::deletedImageRefusal() answers for this group.
                        // It needs no address, so it has the better text when
                        // the one of this record does not resolve.
                        if ($isShared && $inner === $plain($path) && (int)$nodes[$nodeID]['group'] === (int)$node->storagegroupID) {
                            continue;
                        }
                        // PHP makes an integer of a key such as '2024'.
                        $own = (string)$own;
                        $isInside = '' === $store || 0 === strpos($own, $store . '/');
                        $ownInner = $isInside ? ltrim(substr($own, strlen($store)), '/') : '';
                        // A default pool often has the paths of its node.
                        $around[implode('|', array_merge([$nodeID, (int)$isShared, $inner], array_map($plain, $names)))]
                            = [(int)$nodeID, (string)$ftpPath, $names, $inner, $ownInner, rtrim($name, '/'), $isShared];
                    }
                }
            }
        }
        $placed = [];
        foreach ($around as list($nodeID, $ftpPath, $names, $inner, $ownInner, $storeName, $isShared)) {
            $record = $nodes[$nodeID];
            // Two addresses need no slow name lookup, so ask that first.
            if ($isAddress((string)$node->ip) && $isAddress((string)$record['host']) && false === $isSame($nodeID)) {
                continue;
            }
            // The other two questions read these. With one store on the
            // machine nothing is read twice. They ask for the group of $node:
            // that of a queued delete, which the node can have left (#3128).
            $isKnown = $isOwn($nodeID, $ftpPath) && (int)$record['group'] === (int)$node->storagegroupID;
            $images = $isKnown ? [] : StorageNode::itemsAt('image', (int)$record['group'], (string)$record['host'], $ftpPath, false);
            $placed[$nodeID] = $placed[$nodeID] ?? self::placedImages($nodeID);
            // A copy with no ID in its name goes by the path, as in
            // Image::folderUsedAt().
            $copy = $kept ? Image::keptName($inner, (string)substr($inner, 0, (int)strripos($inner, Image::ASIDE))) : null;
            foreach (array_merge($images, $placed[$nodeID]) as $image) {
                if ($image['id'] === $exceptImageID
                    || (0 !== strpos($image['path'] . '/', $inner . '/')
                    && (!$copy || $copy['image'] > 0 || null === Image::keptName($inner, $image['path'])))
                ) {
                    continue;
                }
                $configured = self::configuredRoots($image['id'], $nodeID);
                // Old or incomplete data cannot establish that the image is elsewhere.
                $counts = !$isShared && (!$configured || self::shareRoot($configured, $names));
                if (($counts || ($isBack && $isBack($image['id']))) && $isHere($nodeID)) {
                    return ['id' => $image['id'], 'name' => $image['name'], 'deleted' => false, 'retry' => !$configured];
                }
            }
            $binned = $isKnown ? null : RecycleBin::itemNeedingAt(
                'image',
                $inner,
                (int)$record['group'],
                (string)$record['host'],
                $ftpPath,
                $binNeeds,
                $capture
            );
            if (null !== $binned && $isHere($nodeID)) {
                return $binned + ['deleted' => true];
            }
            if ($capture && !$isShared && self::storeUses($inner, (int)$record['group'], $ownInner) && $isHere($nodeID)) {
                return [
                    'id' => $nodeID, 'name' => (string)$record['name'], 'deleted' => false,
                    'store' => $storeName, 'retry' => true
                ];
            }
        }
        if (null !== $unsure) {
            throw new \DomainException(
                sprintf(
                    _('FOG cannot tell whether %1$s and %2$s (storage node %3$s) are one machine: one of them does not resolve, or one has only IPv4 and the other only IPv6. Correct the address, add the missing address to the storage node, or delete the storage node if it is gone.'),
                    $node->ip,
                    $nodes[$unsure]['host'],
                    $nodes[$unsure]['name']
                ),
                $unsure
            );
        }
        return null;
    }
    /**
     * Whether a folder in an image store is, holds or lies in one that the
     * store uses for more than an image (#3890): a folder of FOG itself, such
     * as the captures in progress, or a sync item of the storage group. The
     * snapin and SSL folders of a node do not count, as in Image::save().
     *
     * A folder that holds the captured node's own store does not count, for
     * example a store /images/dev beside the store /images. What is in that
     * store is its own, and a refusal would stop every capture into it.
     *
     * @param string $inner    The folder in the store, from plainPath().
     * @param int    $groupID  The group of the store's node.
     * @param string $ownInner The captured node's own store in this one, or ''.
     *
     * @throws \PDOException When the read fails, so the caller refuses.
     */
    private static function storeUses(string $inner, int $groupID, string $ownInner): bool
    {
        $items = self::statement(
            'SELECT spPath FROM syncPaths INNER JOIN syncPathGroupAssoc ON spgaSyncPathID = spID WHERE spgaStorageGroupID = ?',
            [$groupID]
        )->fetchAll(\PDO::FETCH_COLUMN);
        $used = array_merge(
            Image::RESERVED_FOLDERS,
            [UploadToken::STAGING, ImageChunker::CHUNK_DIR, ImagePull::PULL_DIR],
            $items
        );
        foreach ($used as $folder) {
            $folder = StorageNode::plainPath((string)$folder);
            if ('' !== $ownInner && 0 === strpos($ownInner . '/', $folder . '/')) {
                continue;
            }
            if (0 === strpos($inner . '/', $folder . '/') || 0 === strpos($folder . '/', $inner . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does nobody know yet where an image has its files on the machine of a
     * node? It moves between two pools there, or its pool is not known.
     *
     * @param object $node    The node record, as for folderNeededBy().
     * @param int    $imageID The image.
     *
     * @throws \Exception When a read fails.
     */
    public static function isPlaceUnknown(object $node, int $imageID): bool
    {
        $assigned = self::statement('SELECT ionNodeID FROM imageOnNode WHERE ionImageID = ?', [$imageID])->fetchAll(\PDO::FETCH_COLUMN);
        $here = array_intersect(array_map('intval', $assigned), array_keys(self::nodesAt($node)));
        foreach (array_merge([(int)$node->id], $here) as $nodeID) {
            if ([] === self::configuredRoots($imageID, $nodeID)) {
                return true;
            }
        }
        return false;
    }

    /** A Phase 4 consumer may read the legacy root only while it is authoritative. */
    public static function usesLegacyImageRoot(int $imageID, int $nodeID): bool
    {
        $row = self::selection($imageID, $nodeID);
        if (!$row || null !== $row['imageID']) {
            return false;
        }
        return (int)$row['isExternal'] || null === $row['defaultPath']
            || ((int)$row['defaultEnabled']
                && rtrim((string)$row['defaultPath'], '/') === rtrim((string)$row['legacyPath'], '/'));
    }

    /**
     * Use a single database snapshot so a concurrent default change cannot
     * make an implicit assignment skip its newly inserted explicit row.
     *
     * @return array<string, mixed>|false
     */
    private static function selection(int $imageID, int $nodeID)
    {
        return self::selections($imageID, 'WHERE n.ngmID = ?', [$nodeID])[0] ?? false;
    }

    /**
     * selection() for each node that a condition gives.
     *
     * @param string    $where The condition on nfsGroupMembers n.
     * @param list<int> $binds Its values.
     *
     * @return list<array<string, mixed>>
     */
    private static function selections(int $imageID, string $where, array $binds): array
    {
        return self::statement(
            'SELECT n.ngmID AS nodeID, n.ngmGroupID AS groupID, n.ngmMemberName AS nodeName, n.ngmHostname AS nodeAddress, '
            . 'n.ngmIsEnabled AS nodeEnabled, n.ngmIsMasterNode AS isMaster, n.ngmMaxClients AS maxClients, n.ngmRootPath AS legacyPath, n.ngmFTPPath AS legacyFtpPath, n.ngmIsExternal AS isExternal, '
            . 'i.ionImageID AS imageID, i.ionMoving AS moving, i.ionPathID AS poolID, '
            . 'p.snpPath AS poolPath, p.snpFtpPath AS poolFtpPath, p.snpEnabled AS poolEnabled, p.snpFilesystemUUID AS poolUuid, '
            . 'd.snpID AS defaultID, d.snpPath AS defaultPath, d.snpFtpPath AS defaultFtpPath, d.snpEnabled AS defaultEnabled, '
            . 'd.snpFilesystemUUID AS defaultUuid '
            . 'FROM nfsGroupMembers n '
            . 'LEFT JOIN imageOnNode i ON i.ionNodeID = n.ngmID AND i.ionImageID = ? '
            . 'LEFT JOIN storageNodePaths p ON p.snpID = i.ionPathID AND p.snpNodeID = n.ngmID '
            . 'LEFT JOIN storageNodePaths d ON d.snpNodeID = n.ngmID AND d.snpDefault = 1 '
            . $where,
            array_merge([$imageID], $binds)
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Carry a legacy edit into the default pool while the caller holds the
     * node row lock. A separately selected default keeps its own paths.
     *
     * A change of only the FTP path also goes to the record of the node's own
     * folder when that is not the default. So it stays the own folder (#4122).
     *
     * @param array{ngmRootPath: string, ngmFTPPath: string} $before
     * @param array{ngmRootPath: string, ngmFTPPath: string} $after
     */
    public static function syncLegacyDefault(int $nodeID, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }
        self::statement(
            'UPDATE storageNodePaths SET snpPath = ?, '
            . 'snpFtpPath = CASE WHEN BINARY snpFtpPath = BINARY ? THEN ? ELSE snpFtpPath END, '
            . 'snpFilesystemUUID = NULL '
            . 'WHERE snpNodeID = ? AND snpDefault = 1 AND BINARY snpPath = BINARY ? '
            . 'AND (BINARY snpPath <> BINARY ? OR (BINARY snpFtpPath = BINARY ? AND BINARY snpFtpPath <> BINARY ?))',
            [
                $after['ngmRootPath'], $before['ngmFTPPath'], $after['ngmFTPPath'], $nodeID,
                $before['ngmRootPath'], $after['ngmRootPath'], $before['ngmFTPPath'], $after['ngmFTPPath']
            ]
        );
        if (!self::samePath($before['ngmRootPath'], $after['ngmRootPath']) || $before['ngmFTPPath'] === $after['ngmFTPPath']) {
            return;
        }
        $pools = self::statement(
            'SELECT snpID, snpPath, snpFtpPath FROM storageNodePaths WHERE snpNodeID = ? FOR UPDATE',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($pools as $pool) {
            if (self::isOwnPool($pool, $before)) {
                self::statement('UPDATE storageNodePaths SET snpFtpPath = ? WHERE snpID = ?', [$after['ngmFTPPath'], $pool['snpID']]);
            }
        }
    }

    /**
     * Filesystem UUID of the local path, or null when it has no usable UUID.
     *
     * Mounts on top of each other give one line each, and an empty one for a
     * mount with no UUID. One disk can be there twice (mount --bind). Two
     * different lines are two disks, so there is no answer.
     */
    public static function filesystemUuid(string $path): ?string
    {
        if (DIRECTORY_SEPARATOR !== '/' || '' === $path || !is_dir($path) || !function_exists('exec')) {
            return null;
        }
        $lines = [];
        $target = escapeshellarg($path) . ' 2>/dev/null';
        exec('findmnt -rn -o UUID --target ' . $target, $lines, $status);
        if (0 === $status && 1 === count(array_unique($lines))) {
            $uuid = self::normalizeUuid(trim($lines[0]));
            if (null !== $uuid) {
                return $uuid;
            }
        }

        // The web user may be unable to probe block devices. The kernel's
        // mount source and the device manager's UUID links are readable.
        $sources = [];
        exec('findmnt -rn -v -o SOURCE --target ' . $target, $sources, $status);
        if (0 !== $status || 1 !== count(array_unique($sources)) || 0 !== strpos($sources[0], '/dev/')) {
            return null;
        }
        $device = realpath($sources[0]);
        if (false === $device || 'block' !== @filetype($device)) {
            return null;
        }
        $links = glob('/dev/disk/by-uuid/*');
        $matches = [];
        foreach (false === $links ? [] : $links as $link) {
            if (is_link($link) && realpath($link) === $device) {
                $matches[] = self::normalizeUuid(basename($link));
            }
        }
        return 1 === count($matches) ? $matches[0] : null;
    }

    /**
     * The node-local writer compares the filesystem backing the selected pool.
     * Legacy paths without a recorded UUID keep their existing behavior.
     */
    public static function assertFilesystem(string $path, ?string $expectedUuid): void
    {
        if (null !== $expectedUuid && self::filesystemUuid($path) !== $expectedUuid) {
            throw self::pathProblem(
                _('The disk of the storage pool %s is not mounted, or another disk is mounted there.'),
                $path,
                _('The disk of the storage pool of the image is not mounted, or another disk is mounted there.')
            );
        }
    }

    /**
     * Installer input from the native records of this machine: one with this
     * address, and one with a name or another address that is proven to be the
     * same machine (StorageNode::sameMachine()). "Nobody can tell" is no proof.
     * The caller verifies the address belongs to a local interface.
     *
     * With $withUnknown, the pools that nobody can tell about are in the list
     * too, with "unknown" true: the installer says so when it exported one.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function installerPools(string $address, bool $withUnknown = false): array
    {
        $pools = self::statement(
            'SELECT p.snpID, p.snpPath, p.snpFilesystemUUID, n.ngmRootPath, n.ngmHostname '
            . 'FROM nfsGroupMembers n JOIN storageNodePaths p ON p.snpNodeID = n.ngmID '
            . 'WHERE n.ngmIsExternal = 0 AND p.snpEnabled = 1 ORDER BY p.snpID'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $mine = [];
        foreach ($pools as $pool) {
            $isHere = self::sameMachine($address, (string)$pool['ngmHostname'], true);
            if ($isHere || ($withUnknown && null === $isHere)) {
                $mine[] = $pool + ['unknown' => null === $isHere];
            }
        }
        return $mine;
    }

    /**
     * The image roots registered to one native node. A null value describes
     * a pool that the serving node could not verify.
     *
     * An empty result means the node still uses its legacy-only listing: its
     * only pool is its own folder. That row normally has a filesystem UUID.
     * Without a local check, only the keys are used to choose the protocol.
     *
     * The node's own folder can be a symbolic link, as a deploy allows it. An
     * additional pool cannot (addPool()).
     *
     * @return array<int, string|null>
     */
    public static function imageListingRoots(int $nodeID, bool $checkLocalMount = false): array
    {
        $rows = self::statement(
            'SELECT p.snpID, p.snpPath, p.snpFilesystemUUID, p.snpEnabled, n.ngmRootPath '
            . 'FROM nfsGroupMembers n JOIN storageNodePaths p ON p.snpNodeID = n.ngmID '
            . 'WHERE n.ngmID = ? AND n.ngmIsExternal = 0 ORDER BY p.snpID',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $roots = [];
        $requiresProbe = false;
        foreach ($rows as $row) {
            $path = rtrim((string)$row['snpPath'], '/');
            $uuid = (string)$row['snpFilesystemUUID'];
            $legacy = $path === rtrim((string)$row['ngmRootPath'], '/');
            $enabled = 1 === (int)$row['snpEnabled'];
            $requiresProbe = $requiresProbe || !$legacy || !$enabled;
            $available = $checkLocalMount && $enabled && '' !== $path
                && ($legacy || realpath($path) === $path) && is_dir($path) && is_readable($path)
                && ('' === $uuid ? $legacy : self::filesystemUuid($path) === $uuid);
            $roots[(int)$row['snpID']] = $available ? $path : null;
        }
        return $requiresProbe ? $roots : [];
    }

    /**
     * The pools of a node that are not disabled.
     *
     * @return int[]
     */
    public static function enabledPools(int $nodeID): array
    {
        return array_map('intval', self::statement(
            'SELECT snpID FROM storageNodePaths WHERE snpNodeID = ? AND snpEnabled = 1 ORDER BY snpID',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Resolve a task's already selected capture pool on its native node.
     *
     * @return array{path: string, ftppath: string, uuid: string}
     */
    public static function capturePool(int $nodeID, int $poolID, bool $checkLocalMount = false): array
    {
        $row = self::statement(
            'SELECT p.snpPath, p.snpFtpPath, p.snpFilesystemUUID '
            . 'FROM storageNodePaths p JOIN nfsGroupMembers n ON n.ngmID = p.snpNodeID '
            . 'WHERE p.snpID = ? AND p.snpNodeID = ? AND p.snpEnabled = 1 AND n.ngmIsExternal = 0',
            [$poolID, $nodeID]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$row || '' === (string)$row['snpFilesystemUUID']
            || '' === (string)$row['snpPath'] || '' === (string)$row['snpFtpPath']
        ) {
            throw new \RuntimeException(_('The capture storage pool is unavailable.'));
        }
        $path = rtrim((string)$row['snpPath'], '/');
        $uuid = (string)$row['snpFilesystemUUID'];
        if ($checkLocalMount) {
            if (realpath($path) !== $path) {
                throw new \RuntimeException(_('The capture storage pool is unavailable.'));
            }
            self::assertFilesystem($path, $uuid);
        }
        return ['path' => $path, 'ftppath' => rtrim((string)$row['snpFtpPath'], '/'), 'uuid' => $uuid];
    }

    /** The SFTP root of a pool, also of one that is disabled. Empty when it is gone. */
    public static function poolFtpPath(int $poolID): string
    {
        return rtrim((string)self::statement('SELECT snpFtpPath FROM storageNodePaths WHERE snpID = ?', [$poolID])->fetchColumn(), '/');
    }

    /**
     * The pool record of the node's own folder, and whether an image without
     * an assignment goes to another folder of the node.
     *
     * @return array{0: ?int, 1: bool}
     */
    public static function ownFolderPool(int $nodeID): array
    {
        $own = null;
        $elsewhere = false;
        $pools = self::statement(
            'SELECT p.snpID, p.snpPath, p.snpFtpPath, p.snpDefault, n.ngmRootPath, n.ngmFTPPath, n.ngmIsExternal '
            . 'FROM storageNodePaths p JOIN nfsGroupMembers n ON n.ngmID = p.snpNodeID '
            . 'WHERE p.snpNodeID = ? ORDER BY p.snpID',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($pools as $pool) {
            if (self::isOwnPool($pool, $pool)) {
                $own = $own ?? (int)$pool['snpID'];
            } elseif ((int)$pool['snpDefault'] && !(int)$pool['ngmIsExternal']) {
                $elsewhere = true;
            }
        }
        return [$own, $elsewhere];
    }

    /**
     * Pool bindings to validate on the nodes of the local archive worker.
     *
     * @param int[] $nodeIDs
     * @return array<int, array{snpID: int|string, snpNodeID: int|string}>
     */
    public static function archivePoolCandidates(array $nodeIDs): array
    {
        if (!$nodeIDs) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($nodeIDs), '?'));
        return self::statement(
            'SELECT p.snpID, p.snpNodeID FROM storageNodePaths p '
            . 'JOIN nfsGroupMembers n ON n.ngmID = p.snpNodeID '
            . 'WHERE p.snpNodeID IN (' . $marks . ') AND n.ngmIsExternal = 0 '
            . 'ORDER BY p.snpNodeID, p.snpID',
            $nodeIDs
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * The pool records of some nodes, each in the one archive store that has
     * its rows. A record that archiveStore() answers with no pool is the own
     * folder of its node, also when it is disabled, has no UUID or another root
     * path, or is on a NAS node. A NAS node has no other pool.
     *
     * @param int[] $nodeIDs
     *
     * @return array{own: array<int, int[]>, extra: array<string, array<int, int>>}
     *   own: node ID => its pool IDs. extra: SFTP root => [pool ID => node ID].
     */
    public static function archivePools(array $nodeIDs): array
    {
        $pools = ['own' => [], 'extra' => []];
        if (!$nodeIDs) {
            return $pools;
        }
        $marks = implode(',', array_fill(0, count($nodeIDs), '?'));
        $rows = self::statement(
            'SELECT p.snpID, p.snpNodeID, p.snpFtpPath, n.ngmFTPPath, n.ngmIsExternal FROM storageNodePaths p '
            . 'JOIN nfsGroupMembers n ON n.ngmID = p.snpNodeID '
            . 'WHERE p.snpNodeID IN (' . $marks . ') ORDER BY p.snpID',
            array_values($nodeIDs)
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (self::isOwnFolder((string)$row['snpFtpPath'], (string)$row['ngmFTPPath'])) {
                $pools['own'][(int)$row['snpNodeID']][] = (int)$row['snpID'];
            } elseif (!(int)$row['ngmIsExternal']) {
                $pools['extra'][rtrim((string)$row['snpFtpPath'], '/')][(int)$row['snpID']] = (int)$row['snpNodeID'];
            }
        }
        return $pools;
    }

    /**
     * Whether a pool is the own folder of its node: the one at the FTP path of
     * the node. It is the legacy route, so it needs no UUID: a remote node
     * reports one only after its installer ran.
     */
    private static function isOwnFolder(string $ftpPath, string $legacyFtpPath): bool
    {
        $ftpPath = rtrim($ftpPath, '/');
        return '' !== $ftpPath && $ftpPath === rtrim($legacyFtpPath, '/');
    }

    /**
     * Resolve an archive's recorded store without consulting Current placement.
     * Only work that already started may use a disabled pool: a deletion, or
     * a pending archive that settles.
     *
     * The UUID is the recorded one. It is null in the node's own folder, also
     * when the pool record of that folder has one: a stale UUID must not refuse
     * work there.
     *
     * @return array{path: string, ftppath: string, poolID: ?int, uuid: ?string}
     */
    public static function archiveStore(
        int $nodeID,
        ?int $poolID,
        bool $checkLocalMount = false,
        bool $started = false,
        bool $moveSource = false
    ): array {
        $row = self::statement(
            'SELECT n.ngmRootPath AS legacyPath, n.ngmFTPPath AS legacy, n.ngmIsExternal AS external, '
            . 'p.snpPath AS path, p.snpFtpPath AS ftp, p.snpFilesystemUUID AS uuid, p.snpEnabled AS enabled '
            . 'FROM nfsGroupMembers n LEFT JOIN storageNodePaths p ON p.snpNodeID = n.ngmID AND p.snpID = ? '
            . 'WHERE n.ngmID = ?',
            [$poolID, $nodeID]
        )->fetch(\PDO::FETCH_ASSOC);
        if (false === $row) {
            throw new \RuntimeException(_('Storage node does not exist.'));
        }
        $legacy = rtrim((string)$row['legacy'], '/');
        if (null === $poolID) {
            if ('' === $legacy) {
                throw new \RuntimeException(_('The archive storage path is unavailable.'));
            }
            return ['path' => (string)$row['legacyPath'], 'ftppath' => $legacy, 'poolID' => null, 'uuid' => null];
        }

        $path = rtrim((string)$row['path'], '/');
        $ftp = rtrim((string)$row['ftp'], '/');
        $uuid = (string)$row['uuid'];
        if (self::isOwnFolder($ftp, $legacy)) {
            return ['path' => (string)$row['legacyPath'], 'ftppath' => $legacy, 'poolID' => null, 'uuid' => null];
        }
        $name = '' === $path ? (string)$poolID : $path;
        if ((int)$row['external'] || '' === $path || '' === $ftp || '' === $uuid
            || (!(int)$row['enabled'] && !$moveSource && !($started && $checkLocalMount))
            || ($checkLocalMount && realpath($path) !== $path)
        ) {
            throw self::pathProblem(_('Archive storage pool %s is unavailable.'), $name, _('The storage pool of the archived image is unavailable.'));
        }
        if ($checkLocalMount) {
            self::assertFilesystem($path, $uuid);
            $root = @stat($path);
            $alias = @stat($ftp);
            if (!$root || !$alias || $root['dev'] !== $alias['dev'] || $root['ino'] !== $alias['ino']) {
                throw self::pathProblem(_('Archive storage pool %s is unavailable.'), $name, _('The storage pool of the archived image is unavailable.'));
            }
        }
        return ['path' => $path, 'ftppath' => $ftp, 'poolID' => $poolID, 'uuid' => $uuid];
    }

    /** Resolve both ends of a move, including a disabled source and the node's own store. */
    public static function archiveMoveStores(int $nodeID, int $source, int $target, bool $local = false): array
    {
        $from = self::archiveStore($nodeID, $source ?: null, $local, false, true);
        $to = self::archiveStore($nodeID, $target ?: null, $local);
        if ($from['poolID'] === $to['poolID']) {
            throw new \RuntimeException(_('The archive move needs two different storage pools'));
        }
        if ($local) {
            ImageArchiveStore::assertDistinctMoveRoots($from['ftppath'], $to['ftppath']);
        }
        return ['from' => $from, 'to' => $to];
    }

    /**
     * Admit a capture before its task is made. Each writer of a new capture
     * task asks this, and pins the pool on the task. The free space comes last:
     * see StoragePools::spaceRefusal(). Its path and numbers are for a user who
     * can see the node, and for a service. For all others they go to the log.
     *
     * @return int|null the pool to pin, null for the store of the node itself
     *
     * @throws DeployRefused when the capture cannot go to its store
     * @throws \PDOException when a read fails, so nothing starts
     */
    public static function admitCapture(Image $image, StorageNode $node): ?int
    {
        try {
            $poolID = self::capturePlacement($image, $node);
            if (null !== $poolID) {
                self::assertCaptureAdmission($image, $node, $poolID);
            }
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new DeployRefused(self::screenText($e, $node), 0, $e);
        }
        $refusal = StoragePools::spaceRefusal($node, $poolID);
        if (null !== $refusal) {
            $short = new \RuntimeException(StoragePools::shortSpaceText());
            throw new DeployRefused(self::screenText(new \RuntimeException($refusal, 0, $short), $node));
        }
        return $poolID;
    }

    /**
     * The nodes that can serve an image now, or that nobody knows about, in the
     * order given (#4172). The choice of a node asks this, and the admission of
     * a deploy follows the same rule, whyNotServed().
     *
     * One read, and no node is asked. When that read fails, every node stays:
     * the check of the chosen node then says what is wrong.
     *
     * @param int[] $nodeIDs
     *
     * @return int[] empty when none can serve
     */
    public static function servableNodes(int $imageID, array $nodeIDs): array
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if ($imageID < 1 || !$nodeIDs) {
            return $nodeIDs;
        }
        try {
            $rows = self::selections($imageID, 'WHERE n.ngmID IN (' . implode(',', array_fill(0, count($nodeIDs), '?')) . ')', $nodeIDs);
        } catch (\PDOException $e) {
            self::logFault($e->getMessage());
            return $nodeIDs;
        }
        $refused = [];
        foreach ($rows as $row) {
            if ('' !== self::whyNotServed($row)) {
                $refused[] = (int)$row['nodeID'];
            }
        }
        return array_values(array_diff($nodeIDs, $refused));
    }

    /**
     * The path of the storage pool that is selected for an image on a node,
     * when that pool is turned off (#4353). The caller has read the values.
     *
     * An external node has no pools of its own, and an image that is being
     * moved waits for the move.
     *
     * @param int|null    $isExternal The external flag of the node.
     * @param int|null    $isMoving   The moving flag of the assignment, null for none.
     * @param string|null $path       The path of the pool, null for no pool.
     * @param int|null    $isEnabled  The switch of the pool, null for no pool.
     */
    public static function offPool(?int $isExternal, ?int $isMoving, ?string $path, ?int $isEnabled): ?string
    {
        return $isExternal || $isMoving || $isEnabled || '' === (string)$path ? null : $path;
    }

    /**
     * The nodes that get no copy of an image, because the storage pool that is
     * selected there is turned off (#4353). Only the nodes that
     * ImageReplicationOverview::snapshot() lists as a target count.
     *
     * @return array<int, string> node ID => the path of the pool
     *
     * @throws \PDOException when the read fails
     */
    public static function offPools(int $imageID): array
    {
        $rows = self::selections(
            $imageID,
            'WHERE n.ngmIsEnabled = 1 AND EXISTS (SELECT 1 FROM images '
            . 'INNER JOIN imageGroupAssoc ON igaImageID = imageID '
            . 'WHERE imageID = ? AND igaStorageGroupID = n.ngmGroupID AND imageEnabled = 1 AND imageReplicate = 1 '
            . 'AND (n.ngmIsMasterNode <> 1 OR n.ngmGroupID <> ' . ImageSource::sourceGroupSubquery('images.imageID') . '))',
            [$imageID]
        );
        $paths = [];
        foreach ($rows as $row) {
            $pool = self::selectedPool($row);
            // The node's own folder with no record has no switch.
            $path = 'legacy' === $pool
                ? null
                : self::offPool($row['isExternal'], $row['moving'], $row[$pool . 'Path'], $row[$pool . 'Enabled']);
            if (null !== $path) {
                $paths[(int)$row['nodeID']] = $path;
            }
        }
        return $paths;
    }

    /**
     * Is there a node, in any storage group, that cannot serve an image now?
     *
     * @param object $image The image that holds the files.
     *
     * @throws \PDOException when the read fails
     */
    public static function isPartlyServed($image): bool
    {
        foreach (self::selections((int)$image->get('id'), '', []) as $row) {
            if ('' !== self::whyNotServed($row)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Refuse a deploy before its task is made, when no storage node can serve
     * the image: each copy is in a storage pool that is turned off, or is not
     * mounted (#4172). Each writer of a new unicast deploy of the current
     * generation asks this.
     *
     * One copy that can serve, or that nobody knows about, lets the deploy
     * start. The computer still asks its own node at its boot, and that check
     * decides. This one asks no node over SSH.
     *
     * @param object $image   The image that holds the files.
     * @param int    $groupID The storage group of the task, 0 for none. It
     *                        counts besides the groups of the image.
     * @param int    $nodeID  The storage node of the task, 0 for none. It counts
     *                        also when it is disabled or has no client slots,
     *                        because a location can send a host there.
     *
     * @throws DeployRefused code 400
     * @throws \PDOException when a read fails, so nothing starts
     */
    public static function assertDeployable($image, int $groupID = 0, int $nodeID = 0): void
    {
        $imageID = (int)$image->get('id');
        // Plain SQL: a list of the API leaves out the nodes that the user
        // cannot see, and a computer can still get the image from those. An
        // image with no group row is on the lowest group.
        self::refuseUnserved($image, self::selections(
            $imageID,
            'WHERE n.ngmGroupID IN (SELECT igaStorageGroupID FROM imageGroupAssoc WHERE igaImageID = ?) '
            . 'OR (n.ngmGroupID = (SELECT MIN(ngID) FROM nfsGroups) '
            . 'AND NOT EXISTS (SELECT 1 FROM imageGroupAssoc WHERE igaImageID = ?)) '
            . 'OR n.ngmGroupID = ? OR n.ngmID = ? ' . self::MASTERS_FIRST,
            [$imageID, $imageID, $groupID, $nodeID]
        ), 'any', $nodeID);
    }

    /**
     * assertDeployable() for a host that a listener, such as the Location
     * plugin, sends to one storage node or to one storage group. No other node
     * counts then.
     *
     * @param object      $image The image that holds the files.
     * @param object|null $node  The storage node, null when only the group is set.
     * @param object|null $group The storage group.
     *
     * @throws DeployRefused code 400
     * @throws \PDOException when a read fails, so nothing starts
     */
    public static function assertDeployableFrom($image, $node, $group): void
    {
        if (null === $node && null === $group) {
            self::assertDeployable($image);
            return;
        }
        $rows = self::selections(
            (int)$image->get('id'),
            (null !== $node ? 'WHERE n.ngmID = ? ' : 'WHERE n.ngmGroupID = ? ') . self::MASTERS_FIRST,
            [(int)(null !== $node ? $node : $group)->get('id')]
        );
        self::refuseUnserved($image, $rows, 'host');
    }

    /**
     * Refuse a multicast deploy when the node that sends it cannot serve the
     * image. Only the master of the storage group sends, so a copy on another
     * node does not help.
     *
     * @param object $image       The image that holds the files.
     * @param int    ...$groupIDs The storage group of each session.
     *
     * @throws DeployRefused code 400
     * @throws \PDOException when a read fails, so nothing starts
     */
    public static function assertMulticast($image, int ...$groupIDs): void
    {
        if (!$groupIDs) {
            return;
        }
        $rows = self::selections(
            (int)$image->get('id'),
            'WHERE n.ngmGroupID IN (' . implode(',', array_fill(0, count($groupIDs), '?')) . ') ' . self::MASTERS_FIRST,
            array_values($groupIDs)
        );
        foreach (array_unique(array_column($rows, 'groupID')) as $groupID) {
            // As StorageGroup::getMasterStorageNode(), without its probe: the
            // enabled masters, or the first node of a group with none.
            $nodes = self::usableRows(array_values(array_filter($rows, static function (array $row) use ($groupID): bool {
                return $row['groupID'] === $groupID;
            })));
            $masters = array_filter($nodes, static function (array $row): bool {
                return 1 === (int)$row['nodeEnabled'] && 1 === (int)$row['isMaster'];
            });
            self::refuseUnserved($image, $masters ?: array_slice($nodes, 0, 1), 'multicast');
        }
    }

    /**
     * The nodes that a deploy can choose from, as StorageGroup::deployNodeIDs():
     * the enabled nodes of a group with client slots, or every node of a group
     * that has none.
     *
     * @param list<array<string, mixed>> $rows   Rows of selections().
     * @param int                        $nodeID A node that counts in any case.
     *
     * @return list<array<string, mixed>>
     */
    private static function usableRows(array $rows, int $nodeID = 0): array
    {
        $isUsable = static function (array $row): bool {
            return 1 === (int)$row['nodeEnabled'] && (int)$row['maxClients'] > 0;
        };
        $served = array_column(array_filter($rows, $isUsable), 'groupID', 'groupID');
        return array_values(array_filter($rows, static function (array $row) use ($isUsable, $served, $nodeID): bool {
            return !isset($served[$row['groupID']]) || $isUsable($row) || $nodeID === (int)$row['nodeID'];
        }));
    }

    /**
     * @param object                     $image The image.
     * @param list<array<string, mixed>> $rows  The nodes of the deploy, from
     *                                          selections().
     * @param string                     $kind  See deployRefusal().
     * @param int                        $nodeID See usableRows().
     *
     * @throws DeployRefused code 400, when none of these nodes can serve
     */
    private static function refuseUnserved($image, array $rows, string $kind, int $nodeID = 0): void
    {
        $serving = [];
        $refusal = [];
        foreach (self::usableRows($rows, $nodeID) as $row) {
            $why = self::whyNotServed($row);
            if ('' === $why) {
                $serving[] = (int)$row['nodeID'];
            } else {
                $refusal = $refusal ?: [$row, $why];
            }
        }
        // Under Require Verified a copy that is not verified cannot serve
        // either. Asked only when a pool is out.
        if ($refusal && (!$serving || !DeployPolicy::filterCandidates((int)$image->get('id'), $serving))) {
            list($row, $why) = $refusal;
            $canRead = self::canReadPath((int)$row['nodeID']);
            if (!$canRead) {
                self::logFaultOnce(
                    (self::isComputer() ? 'A computer' : 'A user') . ' was refused. '
                    . self::deployRefusal($image, $row, $why, $kind, true)
                );
            }
            throw new DeployRefused(
                DeployPolicy::scopedText(
                    self::deployRefusal($image, $row, $why, $kind, $canRead),
                    'moving' === $why
                        ? _('The image cannot be deployed now. FOG moves its files to another storage pool, and no other storage node that this deploy can use can serve it. Try again when the move is done.')
                        : _('The image cannot be deployed. Its storage pool is turned off or its disk is not mounted, and no other storage node that this deploy can use can serve it.'),
                    ['image' => WimEdition::shownID((int)$image->get('id'))]
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }

    /**
     * Why a node cannot serve the copy of an image, from what is known now.
     *
     * Only an image that moves, a pool that is off, or a disk that is not
     * there, is a reason. A folder of the node itself is judged by the move and
     * its switch only.
     *
     * @param array<string, mixed> $row A row of selections().
     *
     * @return string 'moving' (#3128), 'off', 'gone' (this machine), 'recorded'
     *                (another node), or '' when it can serve or nobody knows
     */
    private static function whyNotServed(array $row): string
    {
        if ((int)$row['moving']) {
            return 'moving';
        }
        $pool = self::selectedPool($row);
        if ('legacy' === $pool || (int)$row['isExternal'] || '' === (string)$row[$pool . 'Path']) {
            return '';
        }
        if (!(int)$row[$pool . 'Enabled']) {
            return 'off';
        }
        $path = rtrim((string)$row[$pool . 'Path'], '/');
        $uuid = self::normalizeUuid((string)$row[$pool . 'Uuid']);
        if (null === $uuid || self::isOwnRow($row, $pool) || !self::isManaged($row, $pool)) {
            return '';
        }
        if (FosTlsPin::ownsHost((string)$row['nodeAddress'])) {
            // The disk is on this machine, so the answer is the one of now.
            $found = self::filesystemUuid($path);
            return !is_dir($path) || (null !== $found && $found !== $uuid) ? 'gone' : '';
        }
        // The answer that was read last. An old one says too little: the disk
        // can be back since then, and nothing reads the node again on its own.
        $facts = StoragePools::lastFacts(new StorageNode((int)$row['nodeID']));
        if (null === $facts || abs(time() - (int)$facts['at']) > self::FACTS_AGE) {
            return '';
        }
        $state = StoragePools::state(
            ['path' => $path, 'own' => false, 'filesystemUUID' => $uuid, 'enabled' => true, 'minFree' => 0],
            $facts
        );
        return 'notmounted' === $state['key'] ? 'recorded' : '';
    }

    /**
     * What a user reads when no storage node can serve an image. The pool and
     * the node have a name only for a user who can see the node, and in the log
     * of a service. The screen of a computer that boots has no user. A user who
     * may not see the image gets neither text: see refuseUnserved().
     *
     * @param object               $image The image.
     * @param array<string, mixed> $row   A row of selections().
     * @param string               $why   From whyNotServed().
     * @param string               $kind  'any' node, only the nodes of the 'host',
     *                                    or 'multicast', which has one sender.
     * @param bool                 $named Name the pool and the storage node?
     */
    private static function deployRefusal($image, array $row, string $why, string $kind, bool $named): string
    {
        $name = WimEdition::shownName((int)$image->get('id'), (string)$image->get('name'));
        if (!$named) {
            $texts = 'moving' === $why ? [
                'any' => _('The image %s cannot be deployed now. FOG moves its files to another storage pool, and no other storage node can serve it. Try again when the move is done.'),
                'host' => _('The image %s cannot be deployed now. FOG moves its files to another storage pool, and no other storage node for this host can serve it. Try again when the move is done.'),
                'multicast' => _('The image %s cannot be deployed now. FOG moves its files to another storage pool on the storage node that sends the multicast. Try again when the move is done.')
            ] : [
                'any' => _('The image %s cannot be deployed. Its storage pool is turned off or its disk is not mounted, and no other storage node can serve it.'),
                'host' => _('The image %s cannot be deployed. Its storage pool is turned off or its disk is not mounted, and no other storage node for this host can serve it.'),
                'multicast' => _('The image %s cannot be deployed. Its storage pool on the storage node that sends the multicast is turned off, or its disk is not mounted.')
            ];
            return sprintf($texts[$kind], $name);
        }
        $texts = [
            'any' => [
                'moving' => _('The image %1$s cannot be deployed now. FOG moves its files to another storage pool on the storage node %3$s, and no other storage node can serve it. Try again when the move is done.'),
                'off' => _('The image %1$s cannot be deployed. Its storage pool %2$s on the storage node %3$s is turned off, and no other storage node can serve it.'),
                'gone' => _('The image %1$s cannot be deployed. The disk of its storage pool %2$s on the storage node %3$s is not mounted, and no other storage node can serve it.'),
                'recorded' => _('The image %1$s cannot be deployed. The disk of its storage pool %2$s on the storage node %3$s was not mounted at the last check, and no other storage node can serve it. After you mount the disk, open the Storage Pools tab of the storage node, so that FOG checks it again.')
            ],
            'host' => [
                'moving' => _('The image %1$s cannot be deployed now. FOG moves its files to another storage pool on the storage node %3$s, and no other storage node for this host can serve it. Try again when the move is done.'),
                'off' => _('The image %1$s cannot be deployed. Its storage pool %2$s on the storage node %3$s is turned off, and no other storage node for this host can serve it.'),
                'gone' => _('The image %1$s cannot be deployed. The disk of its storage pool %2$s on the storage node %3$s is not mounted, and no other storage node for this host can serve it.'),
                'recorded' => _('The image %1$s cannot be deployed. The disk of its storage pool %2$s on the storage node %3$s was not mounted at the last check, and no other storage node for this host can serve it. After you mount the disk, open the Storage Pools tab of the storage node, so that FOG checks it again.')
            ],
            'multicast' => [
                'moving' => _('The image %1$s cannot be deployed now. Multicast sends from the storage node %3$s, and FOG moves the files of the image to another storage pool there. Try again when the move is done.'),
                'off' => _('The image %1$s cannot be deployed. Multicast sends from the storage node %3$s, and its storage pool %2$s is turned off.'),
                'gone' => _('The image %1$s cannot be deployed. Multicast sends from the storage node %3$s, and the disk of its storage pool %2$s is not mounted.'),
                'recorded' => _('The image %1$s cannot be deployed. Multicast sends from the storage node %3$s, and the disk of its storage pool %2$s was not mounted at the last check. After you mount the disk, open the Storage Pools tab of the storage node, so that FOG checks it again.')
            ]
        ];
        return sprintf($texts[$kind][$why], $name, $row[self::selectedPool($row) . 'Path'], $row['nodeName']);
    }

    /**
     * Refuse a stored capture task that would not write to the store of its
     * image on this node: it has no pin and the image is on a pool, or it has
     * the pin of another pool. The pool would keep the old files, and a deploy
     * would serve them.
     *
     * @param int $pin the pool on the task, 0 for none
     *
     * @throws DeployRefused code 400, or 500 when a read fails: a client at its
     *                       boot gets this text, so the fault goes to the log
     */
    public static function assertCaptureStore(Image $image, StorageNode $node, int $pin): void
    {
        try {
            $poolID = (int)self::capturePlacement($image, $node);
        } catch (\PDOException $e) {
            self::logFault($e->getMessage());
            throw new DeployRefused(_('The server could not resolve the image storage.'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR, $e);
        } catch (\RuntimeException $e) {
            throw new DeployRefused(self::screenText($e, $node), HTTPResponseCodes::HTTP_BAD_REQUEST, $e);
        }
        if ($poolID !== $pin) {
            throw new DeployRefused(
                _('This capture does not go to the storage pool that its image uses on this storage node, so deploys would still get the old image. Cancel this task and start the capture again. If the new task is refused too, the site of the host sends its captures to another storage node: capture from a host that uses the primary storage group of the image.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }

    /** Check the native capture transport before creating a task on its extra pool. */
    public static function assertCaptureAdmission(Image $image, StorageNode $node, int $poolID): void
    {
        $nodeID = (int)$node->get('id');
        $local = FosTlsPin::ownsHost((string)$node->get('ip'));
        $pool = self::capturePool($nodeID, $poolID, $local);
        if ($local) {
            $root = @stat($pool['path']);
            $alias = @stat($pool['ftppath']);
            if (!$root || !$alias || $root['dev'] !== $alias['dev'] || $root['ino'] !== $alias['ino']) {
                throw new \RuntimeException(_('The capture pool and its SFTP alias do not name the same folder'));
            }
            self::assertPoolWrite($nodeID, $pool['path']);
        }
        // The checkout asks this node over SSH too, also when it is local.
        $ssh = clone self::$FOGSSH;
        try {
            $ssh->username = $node->get('user');
            $ssh->password = $node->get('pass');
            $ssh->host = $node->get('ip');
            if (!$ssh->connect('', $node->sshPort())) {
                // A boot menu can show the answer, so the refusal, which has the
                // address of the node, goes to the log only.
                $isOff = 'connect' === $ssh->lastFailure();
                $text = $isOff
                    ? _('The storage node does not answer over SSH.')
                    : _('FOG cannot sign in to the storage node over SSH, so the capture cannot start. Check the storage account of the node.');
                self::logFault(sprintf('Storage node %s: %s', $node->get('name'), $ssh->failureText($text)));
                if ($isOff && self::canName($nodeID)) {
                    throw self::pathProblem(_('The storage node %s does not answer over SSH.'), (string)$node->get('name'), $text);
                }
                throw new \RuntimeException($text);
            }
            if (!$local && !$ssh->supportsPinnedCapture((string)$node->get('webroot'))) {
                throw new \RuntimeException(_('The storage node does not confirm support for captures on additional pools. Update the node and try again.'));
            }
            if (self::needsPoolArchive($image, $node)) {
                self::assertPoolArchive($node, $ssh);
            }
            if (!$ssh->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['uuid'])) {
                throw new \RuntimeException(_('FOG cannot confirm the capture pool over SSH. Check that the pool is mounted, that its SFTP alias names the same folder, and that the storage account of the node can run commands.'));
            }
        } finally {
            $ssh->disconnect();
        }
    }

    /**
     * Must the node say that it can keep older generations on an additional
     * pool, before a capture of this image goes there (#4001)? This server
     * itself can.
     */
    public static function needsPoolArchive(Image $image, StorageNode $node): bool
    {
        return ImageGenerations::keepFor($image) > 0 && !FosTlsPin::ownsHost((string)$node->get('ip'));
    }

    /**
     * Refuse a node that does not say that it can keep older generations on an
     * additional pool. No answer is a refusal too. Ask needsPoolArchive()
     * first.
     *
     * @param \FOG\Net\FOGSSH $ssh An open session to the node.
     */
    public static function assertPoolArchive(StorageNode $node, $ssh): void
    {
        if (!$ssh->supportsPoolArchive((string)$node->get('webroot'))) {
            throw self::pathProblem(
                _('The storage node %s cannot keep older generations on an additional pool yet. Update the node and try again.'),
                (string)$node->get('name'),
                _('The storage node cannot keep older generations on an additional pool yet. Update the node and try again.')
            );
        }
    }

    /** Check the selected pool on the node that performs the write. */
    public static function assertPoolWrite(int $nodeID, string $path): void
    {
        $pools = self::statement(
            'SELECT n.ngmRootPath, n.ngmIsExternal, p.snpPath, p.snpFilesystemUUID, p.snpEnabled '
            . 'FROM nfsGroupMembers n LEFT JOIN storageNodePaths p ON n.ngmID = p.snpNodeID WHERE n.ngmID = ?',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        if (!$pools) {
            throw new \RuntimeException(_('The capture storage node is unavailable'));
        }
        $path = rtrim($path, '/');
        $legacy = $path === rtrim($pools[0]['ngmRootPath'], '/');
        if ((int)$pools[0]['ngmIsExternal']) {
            if ($legacy) {
                return;
            }
            throw new \RuntimeException(_('The capture storage pool is not configured on this node'));
        }
        foreach ($pools as $pool) {
            if (null !== $pool['snpPath'] && $path === rtrim($pool['snpPath'], '/')) {
                if (!(int)$pool['snpEnabled']) {
                    throw new \RuntimeException(_('The capture storage pool is unavailable.'));
                }
                self::assertFilesystem($path, $pool['snpFilesystemUUID']);
                if (!$legacy) {
                    self::assertManagedExport($path, $pool['snpFilesystemUUID']);
                }
                return;
            }
        }
        if (!$legacy) {
            throw new \RuntimeException(_('The capture storage pool is not configured on this node'));
        }
    }

    /** The NFS server records the currently loaded exports in its export table. */
    private static function assertManagedExport(string $path, ?string $uuid): void
    {
        if (null === $uuid || realpath($path) !== $path || realpath($path . '/dev') !== $path . '/dev') {
            throw new \RuntimeException(_('The capture storage pool is unavailable.'));
        }
        self::assertFilesystem($path . '/dev', $uuid);
        $table = @file_get_contents('/var/lib/nfs/etab');
        $exported = false !== $table ? self::hasExportPair($path, $table) : self::mountdHasExportPair($path);
        if (!$exported) {
            throw new \RuntimeException(_('The capture storage pool needs its NFS export pair'));
        }
    }

    /**
     * Some distributions keep etab root-readable. Check the installed
     * options and ask the existing local mountd whether both paths are live.
     */
    private static function mountdHasExportPair(string $path): bool
    {
        $config = @file_get_contents('/etc/exports.d/fog-pools.exports');
        if (false === $config || !self::hasExportPair($path, $config) || !function_exists('exec')) {
            return false;
        }
        $showmount = is_executable('/usr/sbin/showmount') ? '/usr/sbin/showmount' : '/sbin/showmount';
        $lines = [];
        exec('timeout 3 ' . $showmount . ' --no-headers --exports 127.0.0.1 2>/dev/null', $lines, $status);
        return 0 === $status && self::hasMountdPair($path, implode("\n", $lines));
    }

    /** Does the active export table grant the installer-managed pair? */
    public static function hasExportPair(string $path, string $table): bool
    {
        $root = preg_quote(str_replace(' ', '\\040', $path), '~');
        return 1 === preg_match('~^' . $root . '\h+\*\(ro(?:,|\))~m', $table)
            && 1 === preg_match('~^' . $root . '/dev\h+\*\(rw(?:,|\))~m', $table);
    }

    /** Check the unprivileged mountd listing for the same two public paths. */
    public static function hasMountdPair(string $path, string $table): bool
    {
        $root = preg_quote($path, '~');
        $wildcard = '\h+(?:\*|\(everyone\))\h*$';
        return 1 === preg_match('~^' . $root . $wildcard . '~m', $table)
            && 1 === preg_match('~^' . $root . '/dev' . $wildcard . '~m', $table);
    }

    /**
     * Change only the selected pool's identity after an intentional replacement.
     * The root-side caller verifies the new filesystem on the owning node.
     */
    public static function replaceFilesystemUuid(int $nodeID, int $poolID, string $expected, string $observed): void
    {
        $expected = self::normalizeUuid($expected);
        $observed = self::normalizeUuid($observed);
        if (null === $expected || null === $observed) {
            throw new \InvalidArgumentException(_('A disk replacement requires both filesystem UUIDs'));
        }
        self::$DB->transaction(static function () use ($nodeID, $poolID, $expected, $observed) {
            self::lockNativeNode($nodeID);
            $row = self::statement(
                'SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = ? AND snpID = ? FOR UPDATE',
                [$nodeID, $poolID]
            )->fetch(\PDO::FETCH_ASSOC);
            if (!$row || $row['snpFilesystemUUID'] !== $expected) {
                throw new \RuntimeException(_('The selected storage pool or its recorded UUID changed'));
            }
            self::statement(
                'UPDATE storageNodePaths SET snpFilesystemUUID = ? WHERE snpNodeID = ? AND snpID = ?',
                [$observed, $nodeID, $poolID]
            );
        });
    }

    /**
     * Record the main server's local defaults and preserve all other legacy
     * defaults until those nodes report their own UUID at installer update.
     */
    public static function backfillDefaults(): bool
    {
        $rows = self::statement(
            'SELECT ngmID, ngmHostname, ngmRootPath, ngmFTPPath, ngmIsExternal FROM nfsGroupMembers '
            . 'WHERE NOT EXISTS (SELECT 1 FROM storageNodePaths WHERE snpNodeID = ngmID AND snpDefault = 1)'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $node) {
            $uuid = !(int)$node['ngmIsExternal'] && FosTlsPin::isLocalAddress($node['ngmHostname'])
                ? self::filesystemUuid((string)$node['ngmRootPath'])
                : null;
            self::insertDefault($node, $uuid);
        }
        return true;
    }

    /**
     * Save the UUID reported by the existing authenticated installer request,
     * for the configured path on records at its address. Never overwrite an
     * already recorded UUID when a later installer run sees another disk.
     */
    public static function recordInstallerUuid(string $address, string $path, string $value): bool
    {
        $uuid = self::normalizeUuid($value);
        if (null === $uuid || '' === $path) {
            return false;
        }
        return (bool)self::$DB->transaction(static function () use ($address, $path, $uuid) {
            $nodes = self::statement(
                'SELECT ngmID, ngmRootPath, ngmFTPPath FROM nfsGroupMembers '
                . 'WHERE ngmHostname = ? AND ngmIsExternal = 0 ORDER BY ngmID FOR UPDATE',
                [$address]
            )->fetchAll(\PDO::FETCH_ASSOC);
            $changed = false;
            foreach ($nodes as $node) {
                if (rtrim((string)$node['ngmRootPath'], '/') !== rtrim($path, '/')) {
                    continue;
                }
                $hasDefault = self::statement(
                    'SELECT snpID FROM storageNodePaths WHERE snpNodeID = ? AND snpDefault = 1',
                    [(int)$node['ngmID']]
                )->fetchColumn();
                if (false === $hasDefault) {
                    self::insertDefault($node, $uuid);
                    $changed = true;
                } elseif (self::fillOwnUuid($node, $uuid)) {
                    $changed = true;
                }
            }
            return $changed;
        });
    }

    /**
     * Give the record of the node's own folder its UUID, default or not. A UUID
     * that is there is never replaced. The caller holds the lock of the node.
     *
     * @param array<string, mixed> $node The node row.
     *
     * @return bool true when a record got it
     */
    private static function fillOwnUuid(array $node, string $uuid): bool
    {
        $changed = false;
        $pools = self::statement(
            'SELECT snpID, snpPath FROM storageNodePaths WHERE snpNodeID = ? AND snpFilesystemUUID IS NULL',
            [(int)$node['ngmID']]
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($pools as $pool) {
            if (self::samePath((string)$pool['snpPath'], (string)$node['ngmRootPath'])) {
                self::statement('UPDATE storageNodePaths SET snpFilesystemUUID = ? WHERE snpID = ?', [$uuid, (int)$pool['snpID']]);
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Every storage node record, by ID. With the lock no other request can add
     * a record or change one until the end of the transaction, because the read
     * also locks the gaps between the rows. All callers lock in ID order.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function nodeRows(bool $isLocked): array
    {
        return self::statement(
            'SELECT ngmID AS id, ngmID, ngmGroupID, ngmMemberName, ngmHostname, ngmIsExternal, ngmRootPath, ngmFTPPath,'
            . ' ngmSnapinPath, ngmSSLPath FROM nfsGroupMembers ORDER BY ngmID' . ($isLocked ? ' FOR UPDATE' : '')
        )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
    }

    /**
     * The records of the machine of a node. Two records are one machine by their
     * address (StorageNode::sameMachine()), by their node key, or by the SSH
     * host keys that they reported. A record counts too when it is the same
     * machine as another one of the list.
     *
     * @param array<int, array<string, mixed>>                     $nodes As nodeRows() gives them.
     * @param array{keys: array<int, array>, extra: array<string, string[]>} $marks As machineMarks() gives them.
     *
     * @return array{0: array<int, true>, 1: array<int, true>} by node ID: the
     *   records of the machine, and those that nobody can tell about
     */
    private static function machineOf(int $nodeID, array $nodes, array $marks): array
    {
        $keys = $marks['keys'];
        $look = static function (string $host) use ($marks): array {
            return [self::hostAddresses($host), $marks['extra'][self::hostKey($host)] ?? []];
        };
        $here = [$nodeID => true];
        $unknown = [];
        for ($todo = [$nodeID]; $todo;) {
            $one = array_shift($todo);
            foreach (array_diff_key($nodes, $here) as $id => $node) {
                // An empty value is on no other record.
                $isSame = [] !== array_filter(array_intersect_assoc($keys[$one] ?? [], $keys[$id] ?? []))
                    ? true
                    : StorageNode::sameMachine((string)$nodes[$one]['ngmHostname'], (string)$node['ngmHostname'], $look);
                if (true === $isSame) {
                    $here[$id] = true;
                    $todo[] = $id;
                } elseif (null === $isSame) {
                    $unknown[$id] = true;
                }
            }
        }
        return [$here, array_diff_key($unknown, $here)];
    }

    /**
     * What tells that two records are one machine, apart from their addresses:
     * the keys by node, and the extra addresses by the host name of the node.
     *
     * @param bool $isLocked Read what is stored now, not the snapshot of the
     *                       transaction.
     *
     * @return array{keys: array<int, array>, extra: array<string, string[]>}
     */
    private static function machineMarks(bool $isLocked): array
    {
        $lock = $isLocked ? ' LOCK IN SHARE MODE' : '';
        $marks = ['extra' => []];
        $marks['keys'] = self::statement('SELECT niNodeID, niFingerprint, niSshHostKeys FROM nodeIdentities' . $lock)
            ->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        $rows = self::statement(
            'SELECT ngmHostname, naAddress FROM nodeAddresses JOIN nfsGroupMembers ON ngmID = naStorageNodeID' . $lock
        )->fetchAll(\PDO::FETCH_NUM);
        foreach ($rows as [$host, $address]) {
            $marks['extra'][self::hostKey((string)$host)][] = (string)$address;
        }
        return $marks;
    }

    /** One spelling of a host name: the database compares it with no look at case. */
    private static function hostKey(string $host): string
    {
        return strtolower(rtrim($host));
    }

    /**
     * The addresses of a host name. Each name is looked up once in a request,
     * so the second look, under the lock, does not wait for a name server.
     *
     * @return string[]
     */
    private static function hostAddresses(string $host): array
    {
        return NetworkScopes::addressesByNode([['address' => self::canonicalIP($host)]])[0];
    }

    /**
     * Look up the names of the storage nodes before a change takes the locks. A
     * name server can be slow, and every other change of a node would wait for
     * it. With no extra pool nobody asks for an address, so nothing is done.
     *
     * @param string $host The new address of the changed record, if it has one.
     */
    public static function lookUpNames(string $host = ''): void
    {
        $places = self::places(false);
        foreach ($places['extra'] ? array_merge([$host], array_column($places['nodes'], 'ngmHostname')) : [] as $name) {
            self::hostAddresses((string)$name);
        }
    }

    /**
     * Each folder that some records name: root, FTP, snapin and SSL path, and
     * the two paths of each pool, also of a disabled one. An empty path is none.
     *
     * @param array<int, array<string, mixed>> $nodes As nodeRows() gives them.
     *
     * @return array<int, array{node: int, name: string, pool: ?int, column: string, path: string}>
     */
    private static function storesOf(array $nodes, bool $isLocked): array
    {
        $folders = [];
        foreach ($nodes as $id => $node) {
            foreach (['ngmRootPath', 'ngmFTPPath', 'ngmSnapinPath', 'ngmSSLPath'] as $column) {
                $folders[] = [$id, null, $column, (string)$node[$column]];
            }
        }
        $pools = self::statement(
            'SELECT snpNodeID, snpID, snpPath, snpFtpPath FROM storageNodePaths ORDER BY snpID' . ($isLocked ? ' LOCK IN SHARE MODE' : '')
        )->fetchAll(\PDO::FETCH_NUM);
        foreach ($pools as [$id, $poolID, $path, $ftpPath]) {
            if (isset($nodes[$id])) {
                $folders[] = [(int)$id, (int)$poolID, 'snpPath', (string)$path];
                $folders[] = [(int)$id, (int)$poolID, 'snpFtpPath', (string)$ftpPath];
            }
        }
        $stores = [];
        foreach ($folders as [$id, $poolID, $column, $path]) {
            if ('' !== trim($path)) {
                $stores[] = [
                    'node' => $id,
                    'name' => (string)$nodes[$id]['ngmMemberName'],
                    'pool' => $poolID,
                    'column' => $column,
                    'path' => $path
                ];
            }
        }
        return $stores;
    }

    /** Is one folder the other one, in it or above it? As plainPath() compares. */
    public static function overlaps(string $one, string $two): bool
    {
        $one = rtrim('/' . StorageNode::plainPath($one), '/') . '/';
        $two = rtrim('/' . StorageNode::plainPath($two), '/') . '/';
        return 0 === strpos($one, $two) || 0 === strpos($two, $one);
    }

    /**
     * What a user reads for a folder that overlaps the folder of a store. The
     * text names no folder and no storage node that the user cannot see.
     *
     * @param string $path   The folder.
     * @param array  $store  As storesOf() gives it.
     * @param int    $nodeID The node that has the folder.
     */
    public static function overlapText(string $path, array $store, int $nodeID): string
    {
        if (!self::canName($nodeID, (int)$store['node'])) {
            return _('A folder of this storage node overlaps a folder of another storage node on the same machine. One must not be inside the other.');
        }
        return sprintf(
            _('The folder %1$s overlaps the folder %2$s of the storage node %3$s. One must not be inside the other.'),
            $path,
            rtrim($store['path'], '/') ?: '/',
            $store['name']
        );
    }

    /**
     * What a user reads when the node gave no facts of the folder of a store, so
     * that a link in it can lead to the new pool. As overlapText().
     *
     * @param array $store  As storesOf() gives it.
     * @param int   $nodeID The node that was asked.
     */
    public static function unreadText(array $store, int $nodeID): string
    {
        if (!self::canName($nodeID, (int)$store['node'])) {
            return _('FOG could not read a folder of another storage node on the same machine, so it cannot tell whether the new folder overlaps it.');
        }
        return sprintf(
            _('FOG could not read the folder %1$s of the storage node %2$s, so it cannot tell whether the new folder overlaps it.'),
            rtrim($store['path'], '/') ?: '/',
            $store['name']
        );
    }

    /** Can the user see all of these storage nodes, so that a text can name them? */
    public static function canName(int ...$nodeIDs): bool
    {
        // The installer and a service have no user to hide a name from.
        if (self::$FOGUser instanceof User && self::$FOGUser->isValid() && !Authorization::can('storagenode.view')) {
            return false;
        }
        foreach ($nodeIDs as $id) {
            if (!Authorization::objectInScope('storagenode', $id)) {
                return false;
            }
        }
        return true;
    }

    /**
     * What a user reads when nobody can tell where a record is. Only an add
     * asks, and that needs full access, which sees every storage node.
     */
    private static function unknownText(string $nodeName): string
    {
        return sprintf(
            _('FOG cannot tell whether the storage node %1$s is on the same machine. Correct the address of storage node %1$s first.'),
            $nodeName
        );
    }

    /**
     * The folders of every record of the machine of a node, and why a new pool
     * cannot go to $path there.
     *
     * @param array<int, array<string, mixed>>|null $nodes The locked rows of
     *                                                     nodeRows(), null to
     *                                                     read with no lock.
     *
     * @return array{stores: array<int, array{node: int, name: string, pool: ?int, path: string}>, problems: string[]}
     */
    public static function machineStores(int $nodeID, string $path, ?array $nodes = null): array
    {
        $isLocked = null !== $nodes;
        $nodes = $nodes ?? self::nodeRows(false);
        [$here, $unknown] = self::machineOf($nodeID, $nodes, self::machineMarks($isLocked));
        $stores = self::storesOf(array_intersect_key($nodes, $here), $isLocked);
        $problems = [];
        foreach ($stores as $store) {
            if (self::overlaps($path, $store['path'])) {
                $problems[] = self::overlapText($path, $store, $nodeID);
                break;
            }
        }
        if ($unknown) {
            $problems[] = self::unknownText((string)$nodes[key($unknown)]['ngmMemberName']);
        }
        return ['stores' => $stores, 'problems' => $problems];
    }

    /**
     * The snapin and the SSL folder of each record of the machine of this node.
     * A record that can be this machine counts, because the caller deletes a
     * folder there.
     *
     * @return string[]
     */
    public static function snapinFolders(int $nodeID): array
    {
        $nodes = self::nodeRows(false);
        [$here, $unknown] = self::machineOf($nodeID, $nodes, self::machineMarks(false));
        $stores = array_filter(self::storesOf(array_intersect_key($nodes, $here + $unknown), false), static function (array $store): bool {
            return in_array($store['column'], ['ngmSnapinPath', 'ngmSSLPath'], true);
        });
        return array_values(array_unique(array_column($stores, 'path')));
    }

    /**
     * Is a folder one of these, or in one? A folder above or beside them is
     * not. It compares text, as overlaps().
     *
     * @param string[] $folders
     */
    public static function isInFolders(string $path, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (0 === strpos(StorageNode::plainPath($path) . '/', StorageNode::plainPath($folder) . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every storage node record, every folder, and the extra pools by ID: each
     * one with another path than its node.
     *
     * @return array{nodes: array<int, array<string, mixed>>, stores: array<int, array{node: int, name: string, pool: ?int, column: string, path: string}>, extra: array<int, true>}
     */
    private static function places(bool $isLocked): array
    {
        $nodes = self::nodeRows($isLocked);
        $stores = self::storesOf($nodes, $isLocked);
        $extra = [];
        foreach ($stores as $store) {
            if (null !== $store['pool']) {
                $extra[$store['pool']] = $extra[$store['pool']]
                    ?? !self::samePath($store['path'], (string)$nodes[$store['node']]['ngmRootPath']);
            }
        }
        return ['nodes' => $nodes, 'stores' => $stores, 'extra' => array_filter($extra)];
    }

    /**
     * Each folder with an extra pool that it overlaps, on any machine. One of
     * the two is always an extra pool: two records can share the own folder.
     *
     * @param array $stores As storesOf() gives them.
     * @param array $extra  The extra pools by ID, as in places().
     *
     * @return array<int, array{0: array, 1: array}> the folder, and the extra pool
     */
    private static function overlapPairs(array $stores, array $extra): array
    {
        $pairs = [];
        foreach ($stores as $pool) {
            if (null === $pool['pool'] || !isset($extra[$pool['pool']])) {
                continue;
            }
            foreach ($stores as $store) {
                if ($store['pool'] !== $pool['pool'] && self::overlaps($store['path'], $pool['path'])) {
                    $pairs[] = [$store, $pool];
                }
            }
        }
        return $pairs;
    }

    /**
     * The pools of a node that overlap another folder of its machine now. The
     * rules refuse a change that makes an overlap. But a node key can join two
     * records that were saved apart (#4122).
     *
     * @return array<int, string> the pool ID, 0 for the own folder with no
     *   record => what a user reads
     */
    public static function overlapsOf(int $nodeID): array
    {
        ['nodes' => $nodes, 'stores' => $stores, 'extra' => $extra] = self::places(false);
        $pairs = array_filter(self::overlapPairs($stores, $extra), static function (array $pair) use ($nodeID): bool {
            return in_array($nodeID, array_column($pair, 'node'), true);
        });
        if (!$pairs) {
            return [];
        }
        $here = self::machineOf($nodeID, $nodes, self::machineMarks(false))[0];
        $texts = [];
        foreach ($pairs as [$store, $pool]) {
            if (!isset($here[$store['node']], $here[$pool['node']])) {
                continue;
            }
            if ($pool['node'] === $nodeID) {
                $texts[$pool['pool']] = $texts[$pool['pool']] ?? self::overlapText($pool['path'], $store, $nodeID);
            }
            if ($store['node'] === $nodeID && in_array($store['column'], ['ngmRootPath', 'ngmFTPPath', 'snpPath', 'snpFtpPath'], true)) {
                $id = $store['pool'] ?? 0;
                $texts[$id] = $texts[$id] ?? self::overlapText($store['path'], $pool, $nodeID);
            }
        }
        return $texts;
    }

    /**
     * Lock every storage node record before a change of one, and keep how it is
     * now. assertStoresApart() takes the answer after the change. In
     * asOneChange() it is how it was before the first change.
     *
     * @return array as places(), with the marks of machineMarks()
     */
    public static function lockPlaces(): array
    {
        if (null !== self::$_before) {
            return self::$_before;
        }
        $places = self::places(true);
        // After the change nobody can read what joined two records before.
        return $places + ['marks' => $places['extra'] ? self::machineMarks(true) : ['keys' => [], 'extra' => []]];
    }

    /**
     * Save several node records as one change: all of them, or none. Each save
     * is compared with the state before the first one. Otherwise two records
     * that move together look apart after the first save and joined again after
     * the second one.
     *
     * @param callable $work Does the saves. It can run again, as in
     *                       retryTransaction(), and it throws to undo them.
     * @param string   $host The new address of the records.
     *
     * @return mixed what $work returns
     */
    public static function asOneChange(callable $work, string $host)
    {
        $hasPools = (bool)DatabaseManager::tableColumns('storageNodePaths');
        if ($hasPools) {
            self::lookUpNames($host);
        }
        return self::$DB->retryTransaction(static function () use ($work, $hasPools) {
            self::$_before = $hasPools ? self::lockPlaces() : null;
            try {
                return $work();
            } finally {
                self::$_before = null;
            }
        });
    }

    /**
     * Refuse the change of a node record when a folder of its machine now
     * overlaps an extra pool there, or when an external node has one. The caller
     * wrote the change in the transaction of lockPlaces(), and rolls back.
     *
     * Two folders that overlapped on one machine before the change refuse
     * nothing: this change did not do it, and it must not block an address move.
     * The same goes for an external node that had the pool before.
     *
     * With no extra pool nothing is asked, so the save is as it was. A name is
     * looked up only when the texts of two folders overlap. A record that nobody
     * can place refuses nothing here: an add of a pool asks for that.
     *
     * @param array $before The answer of lockPlaces().
     *
     * @throws \RuntimeException code 409
     */
    public static function assertStoresApart(int $nodeID, array $before): void
    {
        ['nodes' => $nodes, 'stores' => $stores, 'extra' => $extra] = self::places(true);
        // A new root path can also turn the record of the old folder into an
        // extra pool, or name the folder of one, so both looks count.
        $extra += $before['extra'];
        if (!$extra || !isset($nodes[$nodeID])) {
            return;
        }
        foreach ($stores as $pool) {
            if (null === $pool['pool'] || !isset($extra[$pool['pool']])) {
                continue;
            }
            if ($pool['node'] === $nodeID && (int)$nodes[$nodeID]['ngmIsExternal']
                && !((int)($before['nodes'][$nodeID]['ngmIsExternal'] ?? 0) && isset($before['extra'][$pool['pool']]))
            ) {
                throw new \RuntimeException(
                    _('This storage node has more than one storage pool, so it cannot become external. Remove the additional pools first.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
        }
        $pairs = self::overlapPairs($stores, $extra);
        if (!$pairs) {
            return;
        }
        $here = self::machineOf($nodeID, $nodes, self::machineMarks(true))[0];
        foreach ($pairs as [$store, $pool]) {
            if (isset($here[$store['node']], $here[$pool['node']]) && !self::wasOverlap($store, $pool, $before)) {
                throw new \RuntimeException(self::overlapText($store['path'], $pool, (int)$store['node']), HTTPResponseCodes::HTTP_CONFLICT);
            }
        }
    }

    /**
     * Were these two folders there before the change, on one machine, and was
     * the pool an extra one then too? Each must be in the same column: a snapin
     * folder in the pool does not let the image folder follow it.
     *
     * @param array $store  As storesOf() gives it.
     * @param array $pool   The store of the extra pool.
     * @param array $before The answer of lockPlaces().
     */
    private static function wasOverlap(array $store, array $pool, array $before): bool
    {
        if (!isset($before['extra'][$pool['pool']])) {
            return false;
        }
        foreach ([$store, $pool] as $one) {
            $isKnown = false;
            foreach ($before['stores'] as $old) {
                $isKnown = $isKnown || ([$old['node'], $old['pool'], $old['column']] === [$one['node'], $one['pool'], $one['column']]
                    && self::samePath($old['path'], $one['path']));
            }
            if (!$isKnown) {
                return false;
            }
        }
        return isset(self::machineOf((int)$pool['node'], $before['nodes'], $before['marks'])[0][$store['node']]);
    }

    /**
     * Add a native pool whose mounted filesystem UUID is already known. The
     * node's own folder can be added when it has no record: then the record has
     * the paths of the node, and it is the default when the node has none.
     *
     * StoragePools::add() asks the rules that need the node itself. This has the
     * rules that only the locks can answer, for two requests at the same time.
     *
     * @param StorageNode|null $seen    The node that the caller asked. It must
     *                                  still have this address and these paths.
     * @param string|null      $ownUuid The UUID of the node's own folder.
     *
     * @throws \RuntimeException code 409, or 404 when the node is gone
     */
    public static function addPool(
        int $nodeID,
        string $path,
        string $uuid,
        int $minFree = 0,
        ?StorageNode $seen = null,
        ?string $ownUuid = null
    ): int {
        $uuid = self::normalizeUuid($uuid);
        $path = rtrim($path, '/');
        if (null === $uuid || $minFree < 0 || !self::isPoolPath($path) || SyncPathRules::isPoolAliasPath($path)) {
            throw new \InvalidArgumentException(_('A storage pool needs an absolute path, filesystem UUID and valid minimum free space'));
        }
        return (int)self::$DB->transaction(static function () use ($nodeID, $path, $uuid, $minFree, $seen, $ownUuid) {
            $nodes = self::nodeRows(true);
            $node = self::lockNativeNode($nodeID);
            foreach ($seen ? ['ip' => 'ngmHostname', 'path' => 'ngmRootPath', 'ftppath' => 'ngmFTPPath'] : [] as $field => $column) {
                if (rtrim((string)$seen->get($field), '/') !== rtrim((string)$node[$column], '/')) {
                    throw new \RuntimeException(
                        _('The storage node changed while FOG read the folder. Try again.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
            }
            $rows = self::statement(
                'SELECT snpPath, snpDefault FROM storageNodePaths WHERE snpNodeID = ? LOCK IN SHARE MODE',
                [$nodeID]
            )->fetchAll(\PDO::FETCH_ASSOC);
            $hasDefault = [] !== array_filter(array_column($rows, 'snpDefault'));
            if (self::isUnrecordedOwn($path, (string)$node['ngmRootPath'], array_column($rows, 'snpPath'))) {
                self::statement(
                    'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpFilesystemUUID, snpMinFree) '
                    . 'VALUES (?, ?, ?, ?, ?, ?)',
                    [$nodeID, $node['ngmRootPath'], $node['ngmFTPPath'], $hasDefault ? null : 1, $uuid, $minFree]
                );
                return (int)self::$DB->link()->lastInsertId();
            }
            foreach (self::machineStores($nodeID, $path, $nodes)['problems'] as $problem) {
                throw new \RuntimeException($problem, HTTPResponseCodes::HTTP_CONFLICT);
            }
            if (FosTlsPin::isLocalAddress($node['ngmHostname']) && realpath($path) !== $path) {
                throw new \RuntimeException(
                    sprintf(_('Storage path %s is missing or uses a symbolic link'), $path),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!$hasDefault) {
                self::insertDefault($node, null);
            }
            if (null !== $ownUuid) {
                self::fillOwnUuid($node, $ownUuid);
            }
            self::statement(
                'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID, snpMinFree) '
                . 'VALUES (?, ?, ?, ?, ?)',
                [$nodeID, $path, $path, $uuid, $minFree]
            );
            return (int)self::$DB->link()->lastInsertId();
        });
    }

    /**
     * Is a path the own folder of a node that has no record for it?
     *
     * @param string   $root  The root path of the node.
     * @param string[] $pools The paths of its pools.
     */
    public static function isUnrecordedOwn(string $path, string $root, array $pools): bool
    {
        foreach ($pools as $pool) {
            if (self::samePath($pool, $root)) {
                return false;
            }
        }
        return '' !== rtrim($path, '/') && self::samePath($path, $root);
    }

    /** Are two paths the same text, with no look at a slash at the end? */
    public static function samePath(string $one, string $two): bool
    {
        return rtrim($one, '/') === rtrim($two, '/');
    }

    /**
     * Are the two paths of a pool both those of its node? Then the pool is the
     * node's own folder. A column can be NULL.
     */
    public static function isOwnPair(?string $path, ?string $ftpPath, ?string $root, ?string $rootFtp): bool
    {
        return self::samePath((string)$path, (string)$root) && self::samePath((string)$ftpPath, (string)$rootFtp);
    }

    /** Can a pool have this path? A path with a . or .. folder has a second name. */
    public static function isPoolPath(string $path): bool
    {
        return 1 === preg_match(self::POOL_PATH, $path) && !array_intersect(['.', '..'], explode('/', $path));
    }

    /**
     * Lock a pool of a node. The caller holds the lock of the node.
     *
     * @param array<string, mixed> $node The node row.
     *
     * @return array{path: string, own: bool, default: bool, enabled: bool, minFree: int, uuid: string}
     *
     * @throws \RuntimeException code 404
     */
    private static function lockPool(array $node, int $poolID): array
    {
        $pool = self::statement(
            'SELECT snpPath, snpFtpPath, snpDefault, snpEnabled, snpMinFree, snpFilesystemUUID FROM storageNodePaths '
            . 'WHERE snpID = ? AND snpNodeID = ? FOR UPDATE',
            [$poolID, (int)$node['ngmID']]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$pool) {
            throw new \RuntimeException(_('This storage pool was not found on the storage node.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        return [
            'path' => (string)$pool['snpPath'],
            'own' => self::isOwnPool($pool, $node),
            'default' => null !== $pool['snpDefault'],
            'enabled' => 1 === (int)$pool['snpEnabled'],
            'minFree' => (int)$pool['snpMinFree'],
            'uuid' => (string)$pool['snpFilesystemUUID']
        ];
    }

    /**
     * Does a pool record have both paths of its node?
     *
     * @param array<string, mixed> $pool
     * @param array<string, mixed> $node
     */
    private static function isOwnPool(array $pool, array $node): bool
    {
        return self::isOwnPair($pool['snpPath'], $pool['snpFtpPath'], $node['ngmRootPath'], $node['ngmFTPPath']);
    }

    /**
     * The pool records of a node, with its own folder first when that has no
     * record. That folder is then the default, unless a record is.
     *
     * @param array<int, array<string, mixed>> $rows The records of the node.
     * @param array<string, mixed>             $node
     *
     * @return array<int, array<string, mixed>>
     */
    private static function withOwnFolder(array $rows, array $node): array
    {
        foreach ($rows as $row) {
            if (self::isOwnPool($row, $node)) {
                return $rows;
            }
        }
        $hasDefault = [] !== array_filter(array_column($rows, 'snpDefault'));
        array_unshift($rows, [
            'snpID' => null, 'snpPath' => $node['ngmRootPath'], 'snpFtpPath' => $node['ngmFTPPath'],
            'snpDefault' => $hasDefault ? null : 1, 'snpEnabled' => 1, 'snpFilesystemUUID' => null, 'snpMinFree' => 0
        ]);
        return $rows;
    }

    /**
     * The pools of a node, its own folder first when that has no record.
     *
     * @param bool $isCounted Count the images and the generations too.
     *
     * @return array<int, array<string, mixed>> as StoragePools::listing(), with
     *   no state. Empty when the node is gone.
     */
    public static function poolRows(int $nodeID, bool $isCounted): array
    {
        $node = self::nodeRows(false)[$nodeID] ?? null;
        if (null === $node) {
            return [];
        }
        $rows = self::statement(
            'SELECT snpID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID, snpMinFree '
            . 'FROM storageNodePaths WHERE snpNodeID = ? ORDER BY snpID',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $pools = [];
        foreach (self::withOwnFolder($rows, $node) as $row) {
            $pools[] = [
                'id' => null === $row['snpID'] ? null : (int)$row['snpID'],
                'nodeID' => $nodeID,
                'path' => (string)$row['snpPath'],
                'ftppath' => (string)$row['snpFtpPath'],
                'own' => self::isOwnPool($row, $node),
                'filesystemUUID' => $row['snpFilesystemUUID'],
                'default' => null !== $row['snpDefault'],
                'enabled' => 1 === (int)$row['snpEnabled'],
                'minFree' => (int)$row['snpMinFree']
            ];
        }
        if (!$isCounted) {
            return $pools;
        }
        $target = (object)[
            'id' => $nodeID, 'name' => $node['ngmMemberName'], 'ip' => $node['ngmHostname'],
            'storagegroupID' => $node['ngmGroupID'], 'ftppath' => $node['ngmFTPPath']
        ];
        $images = self::imageCounts($target, array_map(static function (array $pool): array {
            return array_values(array_diff([$pool['path'], $pool['ftppath']], ['']));
        }, $pools));
        // NULL is the folder of the node.
        $generations = self::statement(
            'SELECT COALESCE(iaPathID, 0), COUNT(*) FROM imageArchive WHERE iaNodeID = ? GROUP BY COALESCE(iaPathID, 0)',
            [$nodeID]
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        foreach ($pools as $key => $pool) {
            $pools[$key]['images'] = $images[$key];
            $pools[$key]['generations'] = (null !== $pool['id'] ? (int)($generations[$pool['id']] ?? 0) : 0)
                + ($pool['own'] ? (int)($generations[0] ?? 0) : 0);
        }
        return $pools;
    }

    /**
     * How many images have their files in each of some folders of a node, as
     * imagesAtRoot() counts them. An image with no pool of its own goes where
     * the node sends it, so that is asked once and not for each image.
     *
     * @param object               $target  The node record.
     * @param array<int, string[]> $folders The names of each folder.
     *
     * @return array<int, int>
     */
    private static function imageCounts(object $target, array $folders): array
    {
        $found = array_fill_keys(array_keys($folders), []);
        foreach (self::nodesAt($target) as $nodeID => $node) {
            $placed = self::statement(
                'SELECT ionImageID, ionPathID, ionMoving FROM imageOnNode WHERE ionNodeID = ?',
                [$nodeID]
            )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_NUM);
            $images = StorageNode::itemsAt('image', (int)$node['group'], (string)$target->ip, (string)$target->ftppath, false);
            $roots = [];
            foreach (array_unique(array_merge(array_column($images, 'id'), array_keys($placed))) as $imageID) {
                $place = isset($placed[$imageID]) ? implode('|', $placed[$imageID]) : '';
                $roots[$place] = $roots[$place] ?? self::configuredRoots($imageID, (int)$nodeID);
                foreach ($folders as $key => $names) {
                    if (!$roots[$place] || self::shareRoot($roots[$place], $names)) {
                        $found[$key][$imageID] = true;
                    }
                }
            }
        }
        return array_map('count', $found);
    }

    /**
     * Refuse a change of a pool on a storage node.
     *
     * @throws \RuntimeException code 409
     */
    private static function assertMainServer(): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Storage pools must be changed on the main server'), HTTPResponseCodes::HTTP_CONFLICT);
        }
    }

    /**
     * Change the minimum, the switch and the default of a pool.
     *
     * @param array{minFree?: int, enabled?: bool, default?: true} $changes
     *
     * @return array<string, array{0: int, 1: int}> the old and the new value of
     *   each one that changed
     *
     * @throws \RuntimeException code 404 or 409
     */
    public static function changePool(int $nodeID, int $poolID, array $changes): array
    {
        self::assertMainServer();
        return self::$DB->transaction(static function () use ($nodeID, $poolID, $changes): array {
            $node = self::lockNativeNode($nodeID);
            $pool = self::lockPool($node, $poolID);
            $changed = [];
            if (isset($changes['minFree']) && $changes['minFree'] !== $pool['minFree']) {
                self::statement('UPDATE `storageNodePaths` SET snpMinFree = ? WHERE snpID = ?', [$changes['minFree'], $poolID]);
                $changed['minFree'] = [$pool['minFree'], $changes['minFree']];
            }
            if (isset($changes['enabled']) && $changes['enabled'] !== $pool['enabled']) {
                if (!$changes['enabled']) {
                    self::assertPoolIdle($nodeID, $poolID, $pool);
                }
                self::statement('UPDATE `storageNodePaths` SET snpEnabled = ? WHERE snpID = ?', [(int)$changes['enabled'], $poolID]);
                $changed['enabled'] = [(int)$pool['enabled'], (int)$changes['enabled']];
            }
            if (isset($changes['default']) && !$pool['default']) {
                self::changeDefault($nodeID, $poolID);
                $changed['default'] = [0, 1];
            }
            return $changed;
        });
    }

    /**
     * Refuse to turn off a pool that is the default or in use. The caller holds
     * the lock of the pool, and a new capture needs it for its foreign key.
     *
     * @param array{own: bool, default: bool} $pool
     *
     * @throws \RuntimeException code 409
     */
    private static function assertPoolIdle(int $nodeID, int $poolID, array $pool): void
    {
        ImageMoveJob::assertPoolNotMoving($nodeID, $poolID);
        if ($pool['default']) {
            throw new \RuntimeException(
                _('The default storage pool cannot be turned off. Make another pool the default first.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        self::assertNoCapture([$poolID], _('An active capture is using this storage pool'));
        $states = TaskState::getLiveStates();
        // A generation with no pool is in the folder of the node.
        $archive = '(a.iaPathID = ?' . ($pool['own'] ? ' OR (a.iaPathID IS NULL AND a.iaNodeID = ' . $nodeID . ')' : '') . ')';
        $uses = [
            [
                'SELECT taskID FROM tasks JOIN imageOnNode ON ionImageID = taskImageID WHERE ionPathID = ? AND taskStateID IN ('
                . implode(',', array_fill(0, count($states), '?')) . ') LIMIT 1 FOR UPDATE',
                [$poolID, ...$states],
                _('An active task uses an image in this storage pool. Wait until it ends or cancel it.')
            ],
            [
                'SELECT irID FROM imageRestore LEFT JOIN imageArchive a ON a.iaImageID = irSourceImageID AND a.iaGeneration = irGeneration '
                . 'LEFT JOIN imageOnNode ON ionImageID = irNewImageID AND ionPathID = ? '
                . 'WHERE irState IN (' . ImageRestoreManager::openStatesSql() . ') AND (ionImageID IS NOT NULL OR ' . $archive . ') LIMIT 1',
                [$poolID, $poolID],
                _('A restore uses this storage pool. Wait until it is done.')
            ],
            [
                'SELECT idsID FROM imageDeploySources JOIN imageArchive a ON a.iaID = idsArchiveID '
                . "WHERE idsState IN ('preparing', 'ready') AND " . $archive . ' LIMIT 1',
                [$poolID],
                _('A deploy of an archived generation uses this storage pool. Wait until it ends or cancel it.')
            ],
            [
                'SELECT ionImageID FROM imageOnNode WHERE ionPathID = ? AND ionMoving = 1 LIMIT 1 FOR UPDATE',
                [$poolID],
                _('FOG moves the files of an image in this storage pool. Turn off the pool when the move is done.')
            ]
        ];
        foreach ($uses as [$sql, $values, $refusal]) {
            if (false !== self::statement($sql, $values)->fetchColumn()) {
                throw new \RuntimeException($refusal, HTTPResponseCodes::HTTP_CONFLICT);
            }
        }
    }

    /**
     * Put a new image in a pool. It never moves an image: one that has a place
     * on the node, data or a task is refused.
     *
     * @throws \RuntimeException code 404 or 409
     */
    public static function assignImage(int $imageID, int $nodeID, int $poolID): void
    {
        self::assertMainServer();
        self::$DB->transaction(static function () use ($imageID, $nodeID, $poolID): void {
            self::lockNativeNode($nodeID);
            $pool = self::statement(
                'SELECT snpNodeID, snpEnabled FROM storageNodePaths WHERE snpID = ? FOR UPDATE',
                [$poolID]
            )->fetch(\PDO::FETCH_NUM);
            // The same answer for both, so nobody can find the pools of another node.
            if (!$pool || (int)$pool[0] !== $nodeID) {
                throw new \RuntimeException(_('This storage pool was not found on the storage node.'), HTTPResponseCodes::HTTP_NOT_FOUND);
            }
            $generation = self::statement('SELECT imageGeneration FROM images WHERE imageID = ? FOR UPDATE', [$imageID])->fetchColumn();
            if (false === $generation) {
                throw new \RuntimeException(_('This image was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
            }
            $states = TaskState::getLiveStates();
            $task = self::statement(
                'SELECT taskID FROM tasks WHERE taskImageID = ? AND taskStateID IN ('
                . implode(',', array_fill(0, count($states), '?')) . ') LIMIT 1 FOR UPDATE',
                [$imageID, ...$states]
            )->fetchColumn();
            $place = self::statement(
                'SELECT ionPathID FROM imageOnNode WHERE ionImageID = ? AND ionNodeID = ? FOR UPDATE',
                [$imageID, $nodeID]
            )->fetchColumn();
            $refusal = '';
            if (!(int)$pool[1]) {
                $refusal = _('This storage pool is turned off.');
            } elseif (false !== $place) {
                $refusal = _('This image has a storage pool on this storage node already.');
            } elseif ((int)$generation > 0 || false !== $task) {
                $refusal = _('This image has data or an active task, so its storage pool cannot be chosen.');
            }
            if ('' !== $refusal) {
                throw new \RuntimeException($refusal, HTTPResponseCodes::HTTP_CONFLICT);
            }
            self::statement(
                'INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (?, ?, ?)',
                [$imageID, $nodeID, $poolID]
            );
        });
    }

    /**
     * Pin the source and fence Current in the transaction that creates a move
     * job. The caller holds lockImageFiles() and records the job before
     * the transaction commits. It checked the pools and the mounts on the node
     * before, and each step of the job checks them again.
     *
     * @return array{source: int, target: int, generation: int, path: string}
     */
    public static function pinCurrentMove(int $imageID, int $nodeID, int $poolID): array
    {
        self::assertMainServer();
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('A Current move needs a job transaction.');
        }
        $node = self::lockNativeNode($nodeID);
        $image = self::statement(
            'SELECT imageGeneration, imagePath FROM images WHERE imageID = ? FOR UPDATE',
            [$imageID]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$image) {
            throw new \RuntimeException(_('This image was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        $refusals = ImageEngineChange::databaseRefusals(new Image($imageID), true, 'move');
        if ($refusals) {
            throw new \RuntimeException(implode(' ', array_column($refusals, 'text')), HTTPResponseCodes::HTTP_CONFLICT);
        }
        $row = self::selection($imageID, $nodeID);
        if (!$row || !(int)$row['nodeEnabled']) {
            throw new \RuntimeException(_('The storage node is turned off.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        $source = self::currentMoveSource($row);
        if ($source < 1 || $source === $poolID) {
            throw new \RuntimeException(_('Choose a pool other than the current pool.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        $from = self::lockPool($node, $source);
        $to = self::lockPool($node, $poolID);
        if (!$from['enabled'] || !$to['enabled'] || '' === $from['path'] || '' === $to['path']
            || self::overlaps($from['path'], $to['path'])
        ) {
            throw new \RuntimeException(_('The current and destination pools must be enabled and use separate folders.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        if (null === $row['imageID']) {
            self::statement(
                'INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (?, ?, ?, 1)',
                [$imageID, $nodeID, $source]
            );
        } else {
            $changed = self::statement(
                'UPDATE imageOnNode SET ionMoving = 1 WHERE ionImageID = ? AND ionNodeID = ? AND ionPathID = ? AND ionMoving = 0',
                [$imageID, $nodeID, $source]
            )->rowCount();
            if (1 !== $changed) {
                throw new \RuntimeException(_('The image placement changed. Try again.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
        }
        return ['source' => $source, 'target' => $poolID, 'generation' => (int)$image['imageGeneration'], 'path' => (string)$image['imagePath']];
    }

    /** The enabled, UUID-bound pool that a Current job can read or write. */
    public static function currentMovePool(int $nodeID, int $poolID, bool $hold = false): array
    {
        if ($hold) {
            self::lockPool(self::lockNativeNode($nodeID), $poolID);
        }
        return self::capturePool($nodeID, $poolID) + ['id' => $poolID];
    }

    /**
     * The pool that has the files of an image on a node now: the chosen one,
     * else the default one, else the own folder of the node. 0 for none.
     *
     * @param array<string, mixed> $row A row of selection().
     */
    private static function currentMoveSource(array $row): int
    {
        return (int)(null === $row['imageID'] ? ($row['defaultID'] ?? self::ownFolderPool((int)$row['nodeID'])[0]) : $row['poolID']);
    }

    /**
     * Where the current copy of an image is on each native node of some storage
     * groups, and the other pools of that node that are on. It reads the
     * database only. The caller checks what the user can see.
     *
     * @param int[] $groupIDs
     *
     * @return list<array{id: int, name: string, enabled: bool, pool: array{id: ?int, path: string}, others: list<array{id: int, path: string}>}>
     */
    public static function currentPlaces(int $imageID, array $groupIDs): array
    {
        if (!$groupIDs) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($groupIDs), '?'));
        $places = [];
        foreach (self::selections($imageID, "WHERE n.ngmGroupID IN ($marks) AND n.ngmIsExternal = 0 ORDER BY n.ngmMemberName, n.ngmID", array_values($groupIDs)) as $row) {
            $source = self::currentMoveSource($row);
            // With no record, the files are in the own folder of the node.
            $here = ['id' => null, 'path' => (string)$row['legacyPath']];
            $others = [];
            foreach (self::poolRows((int)$row['nodeID'], false) as $pool) {
                $shown = ['id' => $pool['id'], 'path' => $pool['path']];
                if ((int)$pool['id'] === $source) {
                    $here = $shown;
                } elseif (null !== $pool['id'] && $pool['enabled']) {
                    $others[] = $shown;
                }
            }
            $places[] = [
                'id' => (int)$row['nodeID'], 'name' => (string)$row['nodeName'], 'enabled' => 1 === (int)$row['nodeEnabled'],
                'pool' => $here, 'others' => $others
            ];
        }
        return $places;
    }

    /**
     * The two pools of a move, before it starts. Each refusal says what to do.
     * capturePool() refuses a pool with no UUID too, but it does not say that.
     *
     * @return array{from: array<string, mixed>, to: array<string, mixed>} rows of poolRows()
     */
    public static function movePools(int $imageID, int $nodeID, int $poolID): array
    {
        $row = self::selection($imageID, $nodeID);
        $pools = array_column(self::poolRows($nodeID, false), null, 'id');
        $from = $row ? ($pools[self::currentMoveSource($row)] ?? null) : null;
        $to = $pools[$poolID] ?? null;
        if ($row && (int)$row['isExternal']) {
            throw new \RuntimeException(_('This is an external storage node. FOG does not move images on it.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        if (null === $to) {
            throw new \RuntimeException(
                _('This storage node does not have the storage pool that you chose. Load the page again and choose another pool.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if (null === $from || $from['id'] === $to['id']) {
            throw new \RuntimeException(_('Choose a pool other than the current pool.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        foreach ([$from, $to] as $pool) {
            if ('' === (string)$pool['filesystemUUID']) {
                throw self::pathProblem(
                    _('FOG has no filesystem UUID for the storage pool %s. Run the FOG installer on this storage node first.'),
                    $pool['path'],
                    _('The storage pool cannot be used now.')
                );
            }
        }
        return ['from' => $from, 'to' => $to];
    }

    /** End a move that did not switch. The files stay where they are recorded. */
    public static function releaseCurrentMove(int $imageID, int $nodeID): void
    {
        self::assertMainServer();
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The Current placement and job phase must change together.');
        }
        self::statement(
            'UPDATE imageOnNode SET ionMoving = 0 WHERE ionImageID = ? AND ionNodeID = ? AND ionMoving = 1',
            [$imageID, $nodeID]
        );
    }

    /** Record the new pool of Current and lower the fence. */
    public static function switchCurrentMove(int $imageID, int $nodeID, array $pinned): void
    {
        self::assertMainServer();
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The Current placement and job phase must change together.');
        }
        $node = self::lockNativeNode($nodeID);
        self::lockPool($node, $pinned['source']);
        self::lockPool($node, $pinned['target']);
        $image = self::statement(
            'SELECT imageGeneration, imagePath FROM images WHERE imageID = ? FOR UPDATE',
            [$imageID]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$image || (int)$image['imageGeneration'] !== $pinned['generation'] || $image['imagePath'] !== $pinned['path']) {
            throw new \RuntimeException(_('The image changed during the move.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        $changed = self::statement(
            'UPDATE imageOnNode SET ionPathID = ?, ionMoving = 0 WHERE ionImageID = ? AND ionNodeID = ? AND ionPathID = ? AND ionMoving = 1',
            [$pinned['target'], $imageID, $nodeID, $pinned['source']]
        )->rowCount();
        if (1 !== $changed) {
            throw new \RuntimeException(_('The image placement changed. Try again.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
    }

    /** The pool that is recorded for an image on a node, or null. */
    public static function assignedPool(int $imageID, int $nodeID): ?int
    {
        $poolID = self::statement(
            'SELECT ionPathID FROM imageOnNode WHERE ionImageID = ? AND ionNodeID = ?',
            [$imageID, $nodeID]
        )->fetchColumn();
        return false === $poolID ? null : (int)$poolID;
    }

    /**
     * Refuse when the default pool of a node is not in this folder any more. The
     * node stays locked until the COMMIT, and changeDefault() takes that lock too.
     *
     * It compares the folder and not the ID: the node's own folder can have no
     * record, and get one later.
     *
     * @throws \RuntimeException code 404 or 409
     */
    public static function assertDefault(int $nodeID, string $path): void
    {
        self::assertMainServer();
        self::$DB->transaction(static function () use ($nodeID, $path): void {
            $node = self::lockNativeNode($nodeID);
            $rows = self::statement(
                'SELECT snpPath, snpFtpPath, snpDefault, snpEnabled FROM storageNodePaths WHERE snpNodeID = ? FOR UPDATE',
                [$nodeID]
            )->fetchAll(\PDO::FETCH_ASSOC);
            foreach (self::withOwnFolder($rows, $node) as $row) {
                if (null !== $row['snpDefault'] && (int)$row['snpEnabled'] && self::samePath((string)$row['snpPath'], $path)) {
                    return;
                }
            }
            // No user reads this: assignAutomatic() has its own text.
            throw new \RuntimeException('The storage node has another default storage pool now.', HTTPResponseCodes::HTTP_CONFLICT);
        });
    }

    /**
     * Change the pool default, preserving the old effective placement of
     * each known copy without an explicit assignment on this node.
     * The legacy transport fields stay available to unconverted consumers.
     *
     * @throws \RuntimeException code 404 or 409
     */
    public static function changeDefault(int $nodeID, int $pathID): void
    {
        self::assertMainServer();
        self::$DB->transaction(static function () use ($nodeID, $pathID) {
            $node = self::lockNativeNode($nodeID);
            $target = self::lockPool($node, $pathID);
            if (!$target['enabled']) {
                throw new \RuntimeException(_('A storage pool that is turned off cannot be the default. Turn it on first.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            if ('' === $target['uuid']) {
                throw new \RuntimeException(
                    _('This storage pool has no recorded filesystem UUID, so it cannot be the default. Run the installer on the storage node first.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $old = self::statement(
                'SELECT snpID FROM storageNodePaths WHERE snpNodeID = ? AND snpDefault = 1',
                [$nodeID]
            )->fetchColumn();
            if (false === $old) {
                throw new \RuntimeException(_('The storage node has no default pool to preserve'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            if ((int)$old === $pathID) {
                return;
            }
            self::statement(
                'INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) '
                . 'SELECT copies.imageID, ?, ? FROM ('
                . 'SELECT igaImageID AS imageID FROM imageGroupAssoc WHERE igaStorageGroupID = ? '
                // An image with no group row is on the lowest group.
                . 'UNION SELECT imageID FROM images LEFT JOIN imageGroupAssoc ON igaImageID = imageID '
                . 'WHERE igaImageID IS NULL AND ? = (SELECT MIN(ngID) FROM nfsGroups) '
                . 'UNION SELECT ivImageID FROM imageVerifications WHERE ivNodeID = ? '
                . 'UNION SELECT iaImageID FROM imageArchive WHERE iaNodeID = ?'
                . ') copies INNER JOIN images ON images.imageID = copies.imageID '
                . 'LEFT JOIN imageOnNode i ON i.ionImageID = copies.imageID AND i.ionNodeID = ? '
                . 'WHERE i.ionImageID IS NULL',
                [$nodeID, (int)$old, (int)$node['ngmGroupID'], (int)$node['ngmGroupID'], $nodeID, $nodeID, $nodeID]
            );
            self::statement('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = ?', [(int)$old]);
            self::statement('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = ?', [$pathID]);
        });
    }

    /**
     * Remove a pool that is not the default and that nothing uses. It can be the
     * record of the node's own folder. The images and other files stay.
     *
     * @param callable|null $clear Runs after each check of the records and before
     *   the delete, with the pool that goes. The lock on the pool stops a new
     *   capture to it. It throws to refuse.
     *
     * @return array{path: string, own: bool, default: bool, enabled: bool, minFree: int, uuid: string}
     *   the pool that is gone
     *
     * @throws \RuntimeException code 404 or 409
     */
    public static function removePool(int $nodeID, int $pathID, ?callable $clear = null): array
    {
        self::assertMainServer();
        return self::$DB->transaction(static function () use ($nodeID, $pathID, $clear): array {
            $pool = self::lockPool(self::lockNativeNode($nodeID), $pathID);
            ImageMoveJob::assertPoolNotMoving($nodeID, $pathID, true);
            if ($pool['default']) {
                throw new \RuntimeException(_('The default storage pool cannot be removed. Make another pool the default first.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            $queued = self::statement(
                'SELECT q.fdqPathName, q.fdqHoldDoID FROM fileDeleteTargets t JOIN fileDeleteQueue q ON q.fdqID = t.fdtQueueID'
                . ' WHERE t.fdtPoolID = ? LIMIT 1 FOR UPDATE',
                [$pathID]
            )->fetch(\PDO::FETCH_ASSOC);
            if ($queued) {
                throw new \RuntimeException(sprintf(
                    // A held row waits for its entry, so it cannot finish.
                    null !== $queued['fdqHoldDoID']
                        ? _('The files of the image %s in Recently Deleted are in this storage pool. Restore the image or delete it permanently in Recently Deleted before removing this storage pool.')
                        : _('The files of the image %s are in this storage pool, and their delete still waits. It runs by itself. Remove the storage pool after that. To see the delete or to cancel it, open Task Management, tab Queued Path Deletions.'),
                    $queued['fdqPathName']
                ), HTTPResponseCodes::HTTP_CONFLICT);
            }
            self::unpinFinished([$pathID], _('An active capture is using this storage pool'));
            // Image deletion removes a live placement and stores it in
            // Recently Deleted in one transaction. Read the live placement
            // with a lock first, so a concurrent delete cannot hide both.
            $images = count(self::statement(
                'SELECT ionImageID FROM imageOnNode WHERE ionPathID = ? FOR UPDATE',
                [$pathID]
            )->fetchAll(\PDO::FETCH_COLUMN));
            if ($images > 0) {
                throw new \RuntimeException(
                    sprintf(ngettext('%d image uses this pool', '%d images use this pool', $images), $images),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            // A generation with no pool is in the node's own folder. With no
            // record of that folder a restore of it can have no place.
            $archive = self::statement(
                'SELECT iaID FROM imageArchive WHERE iaPathID = ?' . ($pool['own'] ? ' OR (iaPathID IS NULL AND iaNodeID = ' . $nodeID . ')' : '')
                . ' LIMIT 1 FOR UPDATE',
                [$pathID]
            )->fetchColumn();
            if (false !== $archive) {
                throw new \RuntimeException(_('An archived generation is using this storage pool'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            $entries = self::statement(
                "SELECT doID, doName, doDeletedAt, doSnapshot FROM deletedObjects WHERE doType = 'image' FOR UPDATE"
            );
            while ($entry = $entries->fetch(\PDO::FETCH_ASSOC)) {
                $failure = sprintf(
                    _('The copy of %s in Recently Deleted cannot be read. To end this, open Recently Deleted and delete that entry for good.'),
                    RecycleBin::entryLabel($entry)
                );
                try {
                    $snapshot = json_decode((string)$entry['doSnapshot'], true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new \RuntimeException($failure, HTTPResponseCodes::HTTP_CONFLICT, $e);
                }
                if (!is_array($snapshot)) {
                    throw new \RuntimeException($failure, HTTPResponseCodes::HTTP_CONFLICT);
                }
                $paths = array_column((array)($snapshot['tables']['imageOnNode'] ?? []), 'ionPathID');
                if (in_array($pathID, array_map('intval', $paths), true)) {
                    throw new \RuntimeException(_('An image in Recently Deleted is using this storage pool'), HTTPResponseCodes::HTTP_CONFLICT);
                }
                foreach ((array)($snapshot['tables']['imageArchive'] ?? []) as $row) {
                    if ($pathID === (int)($row['iaPathID'] ?? 0)
                        || ($pool['own'] && !isset($row['iaPathID']) && $nodeID === (int)($row['iaNodeID'] ?? 0))
                    ) {
                        throw new \RuntimeException(_('An archived generation in Recently Deleted is using this storage pool'), HTTPResponseCodes::HTTP_CONFLICT);
                    }
                }
            }
            if (null !== $clear) {
                $clear($pool);
            }
            self::statement('DELETE FROM imageArchiveStats WHERE iasNodeID = ? AND iasStoreID = ?', [$nodeID, $pathID]);
            self::statement('DELETE FROM storageNodePaths WHERE snpID = ? AND snpNodeID = ?', [$pathID, $nodeID]);
            return $pool;
        });
    }

    /**
     * Free the pools of storage nodes that the caller deletes in this
     * transaction. The lock on the pools also stops a new pin.
     *
     * @param int[] $nodeIDs
     *
     * @throws \RuntimeException code 409, when a live capture writes to one
     */
    public static function releaseNodePools(array $nodeIDs): void
    {
        if (!$nodeIDs) {
            return;
        }
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Storage node pools must be released on the main server'));
        }
        if (!self::$DB->hasActiveTransaction()) {
            throw new \LogicException('The release of storage pools requires a transaction');
        }
        $pools = self::statement(
            'SELECT snpID FROM storageNodePaths WHERE snpNodeID IN (' . implode(',', array_fill(0, count($nodeIDs), '?')) . ') ORDER BY snpID FOR UPDATE',
            array_values($nodeIDs)
        )->fetchAll(\PDO::FETCH_COLUMN);
        self::unpinFinished(
            $pools,
            _('An active capture writes to a storage pool of this storage node. Wait until it ends or cancel the task, then delete the storage node. If you do not see the task, ask an administrator.')
        );
        self::statement(
            'DELETE FROM fileDeleteTargets WHERE fdtNodeID IN (' . implode(',', array_fill(0, count($nodeIDs), '?')) . ')',
            array_values($nodeIDs)
        );
    }

    /**
     * Clear the pins of the finished captures of these pools. A live one refuses.
     *
     * @param list<int|string> $poolIDs the pools, locked by the caller
     */
    private static function unpinFinished(array $poolIDs, string $refusal): void
    {
        if (!$poolIDs) {
            return;
        }
        self::assertNoCapture($poolIDs, $refusal);
        $pools = implode(',', array_fill(0, count($poolIDs), '?'));
        self::statement('UPDATE tasks SET taskCapturePathID = NULL WHERE taskCapturePathID IN (' . $pools . ')', $poolIDs);
    }

    /**
     * Refuse when a live capture has the pin of one of these pools.
     *
     * @param list<int|string> $poolIDs the pools, locked by the caller
     */
    private static function assertNoCapture(array $poolIDs, string $refusal): void
    {
        $pools = implode(',', array_fill(0, count($poolIDs), '?'));
        $states = TaskState::getLiveStates();
        $marks = implode(',', array_fill(0, count($states), '?'));
        $active = self::statement(
            'SELECT taskID FROM tasks WHERE taskCapturePathID IN (' . $pools . ') AND taskStateID IN (' . $marks . ') LIMIT 1 FOR UPDATE',
            [...$poolIDs, ...$states]
        )->fetchColumn();
        if (false !== $active) {
            throw new \RuntimeException($refusal, HTTPResponseCodes::HTTP_CONFLICT);
        }
    }

    /** @return array<string, mixed> */
    private static function lockNativeNode(int $nodeID): array
    {
        $node = self::statement(
            'SELECT ngmID, ngmGroupID, ngmRootPath, ngmFTPPath, ngmHostname, ngmIsExternal FROM nfsGroupMembers WHERE ngmID = ? FOR UPDATE',
            [$nodeID]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$node) {
            throw new \RuntimeException(_('This storage node was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        if ((int)$node['ngmIsExternal']) {
            throw new \RuntimeException(_('Only native storage nodes can have multiple storage pools'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        return $node;
    }

    /** @param array<string, mixed> $node */
    private static function insertDefault(array $node, ?string $uuid): void
    {
        self::statement(
            'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpFilesystemUUID) '
            . 'VALUES (?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE snpID = snpID',
            [(int)$node['ngmID'], (string)$node['ngmRootPath'], (string)$node['ngmFTPPath'], $uuid]
        );
    }

    /** A filesystem UUID in lower case, or null when the text is none. */
    public static function normalizeUuid(string $uuid): ?string
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/Di', $uuid) ? strtolower($uuid) : null;
    }

    /**
     * No return type: a capture asks folderNeededBy(), and the tests of a
     * capture with no database give a statement of their own.
     *
     * @param list<int|string|null> $parameters
     *
     * @return \PDOStatement
     */
    private static function statement(string $sql, array $parameters = [])
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}
