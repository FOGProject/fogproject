<?php
/**
 * The state of the storage folders of a node (#3995).
 *
 * PHP version 7.4+
 *
 * @category StoragePools
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Db\PDODB;
use FOG\Exception\ServerFault;
use FOG\Items\Image;
use FOG\Items\RowSnapshot;
use FOG\Items\StorageNode;
use FOG\Net\PoolReader;
use FOG\Net\UploadToken;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\MetricsCache;
use FOG\Router\Problem;
use FOG\Service\NodeWrites;

/**
 * Asks a node about its storage folders, at most once a minute, and says what
 * the answer means for a pool. It also has the rules to add, change and remove
 * a pool, for the page and for the API.
 *
 * It also refuses to put an image or a snapin in a storage group that the user
 * cannot see (#4165).
 *
 * These check who asks: listing(), readStates(), check(), assertCanAdd(), add(),
 * edit() and remove(). These ask only which records the user can see:
 * assignNewImage(), automaticPool(), imagePools(), hiddenGroup(), writePlaces(), and
 * every method whose name starts with assert except assertCanAdd() and
 * assertMaster(). The others check nothing, so their caller does that first.
 *
 * A read that signs in to a node, as facts() does, needs `storagenode.edit`. There
 * are two exceptions, and both take their paths from the database:
 * - spaceRefusal(), also when copySpaceRefusal() asks it. It returns only free
 *   space.
 * - automaticPool(). A user with `image.create` can cause its read, at most once a
 *   minute for each node, and never of a node that is hidden from that user. An
 *   answer to that user must not have the facts.
 * lastFacts() and state() sign in nowhere.
 *
 * A refusal is a \RuntimeException with code 400, 404 or 409. A missing
 * permission is the exception of Authorization::assertPermission(), code 403.
 *
 * @category StoragePools
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StoragePools extends FOGBase
{
    /**
     * How many seconds an answer is kept.
     *
     * @var int
     */
    const KEEP = 60;
    /**
     * How many seconds to wait for another reader of the same node. Longer than
     * its read (PoolReader::$_seconds), so two readers never start two ssh.
     *
     * @var int
     */
    const WAIT = 20;
    /**
     * The table of the storage groups of a class, and its columns: the item,
     * the group and the primary flag.
     *
     * @var array<string, string[]>
     */
    private const LINKS = [
        'image' => ['imageGroupAssoc', 'igaImageID', 'igaStorageGroupID', 'igaPrimary'],
        'snapin' => ['snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID', 'sgaPrimary']
    ];
    /**
     * Every `key` that state() gives, in the order in which it looks for them.
     *
     * @var string[]
     */
    const STATES = ['disabled', 'unknown', 'notmounted', 'notready', 'notexported', 'belowminimum', 'ready'];
    /**
     * How many seconds one line in the log stands for the copies that a pool
     * refuses.
     *
     * @var int
     */
    const LOG_EVERY = 3600;
    /**
     * The units of a minimum of free space on a page, in bytes. The steps are of
     * 1024, as in formatByteSize().
     *
     * @var array<string, int>
     */
    const UNITS = ['GB' => 1024 ** 3, 'TB' => 1024 ** 4];
    /**
     * When a copy to a pool was last refused with a line: node ID and pool ID
     * => unix time. In memory only.
     *
     * @var array<string, int>
     */
    private static $_refusedAt = [];

    /**
     * May the user add a pool to this node? The check that add() starts with,
     * for a caller that must know it before it reads anything else.
     *
     * @param int $nodeID The node.
     *
     * @throws \Exception code 403 with no full access, 404 for a hidden node
     *
     * @return void
     */
    public static function assertCanAdd(int $nodeID): void
    {
        self::_node($nodeID, '*');
    }

    /** What a user reads for a minimum that is not a whole number of bytes. */
    public static function minFreeText(): string
    {
        return _('The minimum free space is a whole number of bytes, 0 or more.');
    }

    /**
     * The storage pools of a node, from the database and the answer that was
     * kept last. It signs in nowhere.
     *
     * The node's own folder is always a row. Its `id` is null when it has no
     * record.
     *
     * @param int $nodeID The node.
     *
     * @return array<int, array<string, mixed>> `id`, `nodeID`, `path`,
     *   `ftppath`, `own`, `filesystemUUID`, `default`, `enabled`, `minFree`,
     *   `images`, `generations` and `state`, see state()
     */
    public static function listing(int $nodeID): array
    {
        $node = self::_node($nodeID, 'storagenode.view');
        return self::_withStates($nodeID, self::lastFacts($node));
    }

    /**
     * listing(), with the states of now. It asks the node, at most once a
     * minute.
     *
     * @param int $nodeID The node.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function readStates(int $nodeID): array
    {
        $node = self::_node($nodeID, 'storagenode.edit');
        return self::_withStates($nodeID, self::facts($node, self::_recorded($node), false));
    }

    /**
     * What add() would say about a folder. It saves nothing, and does not stop
     * at the first problem.
     *
     * @param int    $nodeID The node.
     * @param string $path   The folder.
     *
     * @return array{facts: ?array, problems: array<int, array{code: int, text: string}>, needsShared: bool, needsFolder: bool, inUse: string}
     *   `needsShared` is true when add() needs $sharedFilesystem. That problem
     *   is in the list too. `needsFolder` is true when all that is wrong ends
     *   when the folder is made and given to the storage account. `inUse` says
     *   why no command must give it to that account, '' when nothing is known
     *   against it.
     */
    public static function check(int $nodeID, string $path): array
    {
        $node = self::_node($nodeID, '*');
        $looked = self::_look($node, $path, false);
        return [
            'facts' => $looked['facts'],
            'problems' => $looked['problems'],
            'needsShared' => $looked['needsShared'],
            'needsFolder' => $looked['folder'] && !in_array(false, $looked['folder'], true)
                && count($looked['problems']) === count($looked['folder']) + (int)$looked['needsShared'],
            'inUse' => self::_inUse($node, rtrim($path, '/'), $looked['facts'])
        ];
    }

    /**
     * Why a folder must not get a new owner: another program can use it. Only a
     * folder of this machine can be looked at.
     *
     * @param array|null $facts The facts of the folder.
     *
     * @return string '' when it is new, empty, already owned, or not known
     */
    private static function _inUse(StorageNode $node, string $path, ?array $facts): string
    {
        if ('' === (string)($facts['realpath'] ?? '') || $facts['owned'] || !FosTlsPin::ownsHost((string)$node->get('ip')) || !is_dir($path)) {
            return '';
        }
        $names = @scandir($path);
        if (false === $names) {
            return _('FOG shows no command for this folder. It belongs to another account, and FOG cannot see what is in it. Use a new or empty folder.');
        }
        // A new disk has lost+found, and the command itself makes dev.
        return array_diff($names, ['.', '..', 'lost+found', 'dev'])
            ? _('FOG shows no command for this folder. It belongs to another account and has files in it, so another program can need it. Use a new or empty folder.')
            : '';
    }

    /**
     * Add a storage pool to a node. The new pool is on, and it is not the
     * default, except the node's own folder when the node has no default.
     *
     * @param int    $nodeID           The node.
     * @param string $path             The folder.
     * @param mixed  $minFree          The minimum of free bytes, 0 for none.
     * @param bool   $sharedFilesystem True when the user confirmed a folder on
     *                                 the disk of / or of another folder of FOG.
     *
     * @return int the ID of the pool
     */
    public static function add(int $nodeID, string $path, $minFree, bool $sharedFilesystem = false): int
    {
        $node = self::_node($nodeID, '*');
        $minFree = self::minFree($minFree);
        $looked = self::_look($node, $path, $sharedFilesystem);
        foreach ($looked['problems'] as $problem) {
            throw new \RuntimeException($problem['text'], $problem['code']);
        }
        return self::$DB->retryTransaction(static function () use ($nodeID, $node, $path, $minFree, $looked): int {
            $poolID = StoragePaths::addPool($nodeID, $path, $looked['facts']['uuid'], $minFree, $node, $looked['ownUuid']);
            self::_audit(
                Audit::STORAGENODE_POOL_ADDED,
                $node,
                '*',
                sprintf('pool %d %s: minFree %d', $poolID, rtrim($path, '/'), $minFree)
            );
            return $poolID;
        });
    }

    /**
     * Change the minimum, the switch or the default of a pool. All the changes
     * are saved, or none. A new minimum goes to every pool that is attached to
     * the same image store (StoreMinimum), and a user who cannot see each node of
     * that store is refused with a 403.
     *
     * @param int   $nodeID  The node.
     * @param int   $poolID  The pool.
     * @param array $changes `minFree`, `enabled` (a boolean) and `default`
     *                       (true only).
     *
     * @return array<string, mixed> the row as listing() gives it, with `notice`
     */
    public static function edit(int $nodeID, int $poolID, array $changes): array
    {
        $node = self::_node($nodeID, 'storagenode.edit');
        foreach ($changes as $key => $value) {
            if ('minFree' === $key) {
                $changes[$key] = self::minFree($value);
            } elseif ('enabled' === $key && !is_bool($value)) {
                throw new \RuntimeException(_('The value of enabled must be true or false.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
            } elseif ('default' === $key && true !== $value) {
                throw new \RuntimeException(
                    _('A storage node needs a default storage pool. Make another pool the default instead.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            } elseif (!in_array($key, ['enabled', 'default'], true)) {
                throw new \RuntimeException(
                    sprintf(_('A storage pool has no setting %s that can be changed.'), $key),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
        $storeID = isset($changes['minFree']) ? StoreMinimum::storeOf($poolID) : null;
        self::$DB->retryTransaction(static function () use ($nodeID, $poolID, $node, $changes, $storeID): void {
            if (null !== $storeID) {
                StoreMinimum::lock($storeID);
            }
            $changed = StoragePaths::changePool($nodeID, $poolID, $changes);
            if (!$changed) {
                return;
            }
            $texts = [];
            foreach ($changed as $key => [$old, $new]) {
                $texts[] = sprintf('%s %d -> %d', $key, $old, $new);
            }
            if (isset($changed['minFree'])) {
                if ($storeID !== StoreMinimum::storeOf($poolID, true)) {
                    throw new \RuntimeException(
                        _('The image store of this folder changed in the meantime. Try again.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                if (null !== $storeID) {
                    StoreMinimum::set($storeID, $changed['minFree'][1], [$poolID => $changed['minFree'][0]]);
                    $texts[] = sprintf('minFree for each pool of image store %d', $storeID);
                }
            }
            self::_audit(
                Audit::STORAGENODE_POOL_CHANGED,
                $node,
                'storagenode.edit',
                sprintf('pool %d: %s', $poolID, implode(', ', $texts))
            );
        });
        foreach (self::_withStates($nodeID, self::lastFacts($node)) as $row) {
            if ($poolID === $row['id']) {
                $isOff = false === ($changes['enabled'] ?? null);
                return $row + ['notice' => $isOff && !$row['own'] ? self::_exportNotice() : null];
            }
        }
        throw self::_notFound();
    }

    /**
     * Remove a pool that nothing uses. The files on the disk stay, except the
     * uploads of captures that were cut off (#4172). The answer names the folder
     * of the older generations when it is there (#4185).
     *
     * @param int $nodeID The node.
     * @param int $poolID The pool.
     *
     * @return string|null what the user must still do on the node
     */
    public static function remove(int $nodeID, int $poolID): ?string
    {
        $node = self::_node($nodeID, '*');
        $record = null;
        foreach (StoragePaths::poolRows($nodeID, false) as $row) {
            // The sweep of old uploads goes on in the folder of the node itself.
            if ($poolID === $row['id'] && !$row['own']) {
                $record = $row;
            }
        }
        // Before the transaction: a node that does not answer holds no lock.
        $ssh = null === $record ? null : self::_poolSession($node, $record);
        // A second try of the transaction keeps what the first one deleted.
        $deleted = [];
        $isRead = false;
        $archives = '';
        try {
            $notice = self::$DB->retryTransaction(static function () use ($nodeID, $poolID, $node, $record, $ssh, &$deleted, &$isRead, &$archives): ?string {
                $pool = StoragePaths::removePool($nodeID, $poolID, static function () use ($record, $ssh, &$deleted, &$isRead, &$archives): void {
                    if (null === $record) {
                        return;
                    }
                    if (null !== $ssh) {
                        $isRead = self::_clearUploads($ssh, $record, $deleted) || $isRead;
                    }
                    $archives = self::_archiveNotice($ssh, $record);
                });
                self::_audit(
                    Audit::STORAGENODE_POOL_REMOVED,
                    $node,
                    '*',
                    sprintf('pool %d %s', $poolID, $pool['path']) . ($deleted ? ', deleted: ' . implode(', ', $deleted) : '')
                );
                if ($pool['own']) {
                    return null;
                }
                return self::_exportNotice() . ($isRead ? '' : ' ' . sprintf(
                    _('FOG could not look for uploads of failed captures in this storage pool. They are in the folder %s, if there are any. FOG does not delete them later.'),
                    $pool['path'] . '/' . UploadToken::STAGING
                )) . $archives;
            });
            if (null !== $record) {
                // So a pool that is added here later is compared again (#4248).
                StorePlaces::remove($nodeID, (string)$record['ftppath']);
            }
            return $notice;
        } catch (\Throwable $e) {
            // The pool stays, but these files are gone.
            if ($deleted) {
                self::_audit(
                    Audit::STORAGENODE_POOL_CHANGED,
                    $node,
                    '*',
                    sprintf('pool %d not removed, deleted: %s', $poolID, implode(', ', $deleted))
                );
            }
            throw $e;
        } finally {
            if (null !== $ssh) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * An SSH session to a node that has the disk of a pool mounted.
     *
     * @param array<string, mixed> $pool A row of StoragePaths::poolRows().
     *
     * @return \FOG\Net\FOGSSH|null null when the node or the disk does not answer
     */
    private static function _poolSession(StorageNode $node, array $pool)
    {
        if ('' === (string)$pool['filesystemUUID']) {
            // Nothing says which disk it is.
            return null;
        }
        try {
            $ssh = clone self::$FOGSSH;
            $ssh->username = $node->get('user');
            $ssh->password = $node->get('pass');
            $ssh->host = $node->get('ip');
            if (!$ssh->connect('', $node->sshPort())) {
                return null;
            }
            if ($ssh->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['filesystemUUID'])) {
                return $ssh;
            }
            $ssh->disconnect();
        } catch (\Throwable $e) {
            self::logFault(sprintf('The storage pool %s was not read: %s', $pool['path'], $e->getMessage()));
        }
        return null;
    }

    /**
     * Delete the uploads of captures that were cut off, before their pool goes.
     * CaptureLeftovers sweeps recorded pools only, so nothing deletes them later.
     *
     * The caller holds the lock on the pool, and no live capture has its pin. An
     * upload with a .part file, or with no file, is not a whole capture. All
     * other uploads can be one that FOG promised to keep, so a person decides.
     *
     * @param \FOG\Net\FOGSSH     $ssh  From _poolSession().
     * @param array<string, mixed> $pool A row of StoragePaths::poolRows().
     * @param string[]             $deleted The folders that lost files, also when it throws.
     *
     * @throws \RuntimeException code 409, with the folder that is in the way
     *
     * @return bool false when the pool could not be read. Nothing is gone then.
     */
    private static function _clearUploads($ssh, array $pool, array &$deleted): bool
    {
        $isKind = static function (string $path, int $kind) use ($ssh): bool {
            $stat = @$ssh->sftp_lstat($path);
            return is_array($stat) && $kind === ((int)($stat['mode'] ?? 0) & 0170000);
        };
        $staging = rtrim($pool['ftppath'], '/') . '/' . UploadToken::STAGING;
        if (!$isKind($staging, 0040000)) {
            // No capture over HTTPS yet, or something that FOG did not make.
            return $ssh->isGone($staging);
        }
        $names = $ssh->listDir($staging);
        if (null === $names) {
            return false;
        }
        $refuse = static function (string $name) use ($pool): \RuntimeException {
            return new \RuntimeException(
                sprintf(
                    _('The folder %s on the storage node has the upload of a failed capture. Copy what you need, delete the folder, and remove the storage pool again.'),
                    rtrim($pool['path'], '/') . '/' . UploadToken::STAGING . '/' . $name
                ),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        };
        // Every folder is judged before the first file goes, so a refusal
        // changes nothing.
        $cut = [];
        foreach ($names as $name) {
            $dir = $staging . '/' . $name;
            if ($name !== UploadToken::macDir($name) || !$isKind($dir, 0040000)) {
                continue;
            }
            $files = $ssh->listDir($dir);
            if (null === $files) {
                return false;
            }
            $isCut = [] === $files;
            $isPlain = true;
            foreach ($files as $file) {
                $isCut = $isCut || UploadToken::PART_SUFFIX === substr($file, -strlen(UploadToken::PART_SUFFIX));
                $isPlain = $isPlain && $isKind($dir . '/' . $file, 0100000);
            }
            if (!$isCut || !$isPlain) {
                throw $refuse((string)$name);
            }
            $cut[$name] = $files;
        }
        foreach ($cut as $name => $files) {
            $dir = $staging . '/' . $name;
            foreach ($files as $file) {
                if (!$ssh->unlinkFile($dir . '/' . $file)) {
                    throw $refuse((string)$name);
                }
                $deleted[$name] = UploadToken::STAGING . '/' . $name;
            }
            if (!@$ssh->sftp_rmdir($dir)) {
                throw $refuse((string)$name);
            }
            $deleted[$name] = UploadToken::STAGING . '/' . $name;
        }
        // It stays when it has something else in it.
        @$ssh->sftp_rmdir($staging);
        return true;
    }

    /**
     * What a user reads about the older generations that this server left in a
     * pool, and about the folders of moves. FOG does not delete them. The text
     * names the folder of this server only: other FOG servers can use the rest
     * of .chunks.
     *
     * @param \FOG\Net\FOGSSH|null $ssh  From _poolSession().
     * @param array<string, mixed> $pool A row of StoragePaths::poolRows().
     *
     * @return string '' or a text that starts with a space
     */
    private static function _archiveNotice($ssh, array $pool): string
    {
        $server = ImageArchiveStore::serverDir((string)self::getSetting('FOG_UUID'));
        if ('' === $server) {
            return '';
        }
        $folder = '/.chunks/' . $server;
        $onNode = rtrim($pool['ftppath'], '/') . $folder;
        if (null !== $ssh && $ssh->isGone($onNode)) {
            return '';
        }
        $shown = rtrim($pool['path'], '/') . $folder;
        $names = null !== $ssh && false !== @$ssh->sftp_lstat($onNode) ? $ssh->listDir($onNode) : null;
        $moves = in_array('move', (array)$names, true) ? $ssh->listDir($onNode . '/move') : [];
        if (null === $names || null === $moves) {
            return ' ' . sprintf(
                _('FOG could not look for older generations of images in this storage pool. They are in the folder %s, if there are any. FOG does not delete them.'),
                $shown
            );
        }
        $texts = [];
        if (array_intersect(['archive', 'store', 'pending'], $names)) {
            $texts[] = sprintf(_('The folder %s stays on the disk. It can hold older generations of images. FOG does not delete it.'), $shown);
        }
        // What a move left (ImageMoveJob, #3128).
        sort($moves);
        foreach ($moves as $name) {
            if (!preg_match('/\A[0-9a-f]{32}-(new|old)\z/D', (string)$name, $kind)) {
                continue;
            }
            $texts[] = sprintf(
                'old' === $kind[1]
                    ? _('The folder %s has the old files of an image that FOG moved. It can be incomplete. Check that the image deploys, then delete this folder by hand.')
                    : _('The folder %s is a copy that FOG does not use. Delete it by hand.'),
                "$shown/move/$name"
            );
        }
        return [] === $texts ? '' : ' ' . implode(' ', $texts);
    }

    /**
     * The storage groups of an image or a snapin, and the master node of its
     * primary one. It reads the rows themselves: a list leaves out what a plugin
     * hides, so it would give a hidden default group as another one (#4164). No
     * row means the lowest group.
     *
     * @param int    $id    The image or the snapin.
     * @param string $class `image` or `snapin`.
     *
     * @return array [int[], int|null]
     */
    public static function groupsAndMaster(int $id, string $class = 'image'): array
    {
        list($table, $item, $group, $primary) = self::LINKS[$class];
        $rows = RowSnapshot::rows(
            "SELECT `$group` AS `g` FROM `$table` WHERE `$item` = :id ORDER BY `$primary` = '1' DESC, `$group`",
            [':id' => $id]
        );
        $groupIDs = array_map('intval', array_column($rows, 'g')) ?: [self::defaultGroupID()];
        return [$groupIDs, StorageNode::groupMasterID($groupIDs[0])];
    }

    /**
     * The default storage group: the lowest one. An image or a snapin in no
     * group uses it.
     *
     * @param int[] $without Groups to leave out, IDs above 0.
     *
     * @return int 0 when there is none
     */
    public static function defaultGroupID(array $without = []): int
    {
        $where = $without ? ' WHERE `ngID` NOT IN (' . implode(',', $without) . ')' : '';
        return (int)(RowSnapshot::rows('SELECT MIN(`ngID`) AS `g` FROM `nfsGroups`' . $where)[0]['g'] ?? 0);
    }

    /**
     * Put a new image in the pool that was chosen for it. The caller checked
     * `image.create`.
     *
     * @param int      $imageID  The new image.
     * @param int[]    $groupIDs Every storage group of the image. An ID below 1
     *                           means no group.
     * @param int|null $nodeID   The master node of the primary group, if any.
     * @param int      $poolID   The pool.
     *
     * @return void
     */
    public static function assignNewImage(int $imageID, array $groupIDs, ?int $nodeID, int $poolID): void
    {
        self::assertGroupsSeen($groupIDs);
        $nodeID = self::assertMaster($groupIDs, $nodeID);
        self::$DB->retryTransaction(static function () use ($imageID, $nodeID, $poolID): void {
            StoragePaths::assignImage($imageID, $nodeID, $poolID);
        });
    }

    /**
     * Refuse a pool for an image whose primary storage group is missing or has no
     * master node.
     *
     * @param int[]    $groupIDs The storage groups, the primary one first.
     * @param int|null $nodeID   The master node of the primary one, if any.
     *
     * @throws \RuntimeException code 404 or 409
     *
     * @return int the master node
     */
    public static function assertMaster(array $groupIDs, ?int $nodeID): int
    {
        $groupID = $groupIDs[0] ?? 0;
        // A server with no storage group gives the image the group 0.
        if ($groupID < 1
            || (null === $nodeID && !RowSnapshot::rows('SELECT 1 FROM `nfsGroups` WHERE `ngID` = :id', [':id' => $groupID]))
        ) {
            throw self::groupNotFound();
        }
        if (null === $nodeID) {
            throw new \RuntimeException(
                _('The storage group of this image has no master node, so no storage pool can be chosen.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        return $nodeID;
    }

    /**
     * The pool for a new image that asks for Automatic: the one with the most free
     * space above its minimum. On equal values the default pool wins, then the
     * lowest ID.
     *
     * A node with one choice and an external store use the default pool, whatever
     * its state, and are not asked. Any other node is asked, at most once a minute.
     * That can take WAIT and the read, so call it with no open transaction. It
     * closes the PHP session first, or each other page of the user waits too.
     *
     * It writes nothing. assignAutomatic() puts the image in the pool.
     *
     * @param int $groupID The primary storage group of the image.
     * @param int $nodeID  The master node of that group.
     *
     * @throws \RuntimeException code 404 for a hidden group or node, 409 when no
     *   pool can take the image
     *
     * @return array{nodeID: int, pool: ?array<string, mixed>, chosen: bool} `pool`
     *   is a row of StoragePaths::poolRows(). `chosen` is false when there was
     *   nothing to choose.
     */
    public static function automaticPool(int $groupID, int $nodeID): array
    {
        if (!self::_isSeen('storagegroup', $groupID)) {
            throw self::groupNotFound();
        }
        if (!self::_isSeen('storagenode', $nodeID)) {
            throw self::_notFound();
        }
        $node = new StorageNode($nodeID);
        $pools = self::_newImageChoices($nodeID);
        if (count($pools) < 2 || $node->get('isExternal')) {
            return ['nodeID' => $nodeID, 'pool' => $pools[0] ?? null, 'chosen' => false];
        }
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $answer = self::facts($node, array_column($pools, 'path'), false);
        $overlaps = StoragePaths::overlapsOf($nodeID);
        $winner = null;
        $most = 0;
        $reasons = [];
        // In the order that decides between equal values.
        foreach ($pools as $pool) {
            $state = self::_stateWithOverlap($pool, $answer, $overlaps);
            if ('ready' !== $state['key']) {
                $why = $state['why'] ?? $state['problem'];
                $reasons[] = $pool['path'] . ': ' . $state['key'] . (null === $why ? '' : " ($why)");
            } elseif (null === $state['free']) {
                $reasons[] = $pool['path'] . ': free space not known';
            } elseif (null === $winner || $state['free'] - $pool['minFree'] > $most) {
                $winner = $pool;
                $most = $state['free'] - $pool['minFree'];
            }
        }
        if (null === $winner) {
            self::logFault(sprintf('No storage pool of storage node %d can take a new image. %s', $nodeID, implode('; ', $reasons)));
            throw new \RuntimeException(
                sprintf(
                    _('FOG found no storage pool on %s that can take a new image now. Choose a storage pool yourself, or ask an administrator to look at the Storage Pools tab of the storage node.'),
                    $node->get('name')
                ),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        return ['nodeID' => $nodeID, 'pool' => $winner, 'chosen' => true];
    }

    /**
     * Put a new image in the pool that automaticPool() chose, in the transaction
     * that saves the image. A default pool that won gets no row.
     *
     * The caller checked `image.create` and that the user can see the storage
     * groups of the image.
     *
     * @param int   $imageID The new image.
     * @param array $choice  What automaticPool() gave.
     *
     * @throws \RuntimeException code 409 when the master node or the pool changed
     *
     * @return void
     */
    public static function assignAutomatic(int $imageID, array $choice): void
    {
        $nodeID = self::groupsAndMaster($imageID)[1];
        $changed = new \RuntimeException(
            _('The storage node or its storage pools changed while FOG chose a storage pool. Try again.'),
            HTTPResponseCodes::HTTP_CONFLICT
        );
        if ($choice['nodeID'] !== $nodeID) {
            throw $changed;
        }
        if (!$choice['chosen']) {
            return;
        }
        try {
            if ($choice['pool']['default']) {
                StoragePaths::assertDefault($nodeID, $choice['pool']['path']);
            } else {
                StoragePaths::assignImage($imageID, $nodeID, $choice['pool']['id']);
            }
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            // A pool or a node that is gone is a 404 there.
            throw $changed;
        }
    }

    /**
     * The storage groups of some images or snapins, for assertPlacesSeen(). Read
     * it before the write. Null when nothing can be hidden from the user.
     *
     * It reads the rows themselves, as groupsAndMaster() does. No row means the
     * lowest group.
     *
     * @param int[]  $ids   The items that the write can move.
     * @param string $class `image` or `snapin`.
     *
     * @throws \PDOException when a read fails
     *
     * @return array<string, array<int, array{groups: int[], flagged: int[], primary: int}>>|null
     *   by class and ID
     */
    public static function places(array $ids, string $class = 'image'): ?array
    {
        $ids = array_unique(self::positiveIntIds($ids));
        if (!$ids || !self::canHidePlace()) {
            return null;
        }
        list($table, $item, $group, $primary) = self::LINKS[$class];
        $groups = $flagged = [];
        $rows = RowSnapshot::rows(
            "SELECT `$item` AS `i`, `$group` AS `g`, `$primary` = '1' AS `p` FROM `$table`"
            . " WHERE `$item` IN (" . implode(',', $ids) . ") ORDER BY `$group`"
        );
        foreach ($rows as $row) {
            $groups[(int)$row['i']][] = (int)$row['g'];
            if (1 === (int)$row['p']) {
                $flagged[(int)$row['i']][] = (int)$row['g'];
            }
        }
        $default = self::defaultGroupID();
        $places = [];
        foreach ($ids as $id) {
            $in = $groups[$id] ?? [$default];
            $places[$id] = [
                'groups' => $in,
                'flagged' => $flagged[$id] ?? [],
                'primary' => $flagged[$id][0] ?? $in[0]
            ];
        }
        return [$class => $places];
    }

    /**
     * Refuse a write that added an image or a snapin to a storage group, or made
     * a group the primary one, when the user cannot see it (#4165). Call it
     * after the write, in its transaction.
     *
     * When the primary group is removed, another group of the item takes its
     * place. The item was in that one already, so it is not checked.
     *
     * @param array|null $before What places() gave before the write.
     *
     * @throws \RuntimeException code 404
     *
     * @return void
     */
    public static function assertPlacesSeen(?array $before): void
    {
        self::assertGroupsSeen(self::newGroups($before));
    }

    /**
     * The groups that assertPlacesSeen() checks.
     *
     * @param array|null $before What places() gave before the write.
     *
     * @return int[]
     */
    public static function newGroups(?array $before): array
    {
        if (null === $before) {
            return [];
        }
        $class = (string)key($before);
        $check = [];
        foreach ((self::places(array_keys($before[$class]), $class) ?? [])[$class] ?? [] as $id => $now) {
            $was = $before[$class][$id];
            $known = [$was['primary']];
            if (!in_array($was['primary'], $now['groups'], true)) {
                $known[] = $now['primary'];
            }
            $made = array_diff($now['flagged'], $was['flagged']);
            $made[] = $now['primary'];
            $check = array_merge($check, array_diff($now['groups'], $was['groups']), array_diff($made, $known));
        }
        return $check;
    }

    /**
     * Refuse a storage group that the user cannot see, or with a master node
     * that the user cannot see.
     *
     * @param int[] $groupIDs The groups. An ID below 1 means no group.
     *
     * @throws \RuntimeException code 404
     *
     * @return void
     */
    public static function assertGroupsSeen(array $groupIDs): void
    {
        $hidden = self::hiddenGroup($groupIDs);
        if (null !== $hidden) {
            throw 'storagegroup' === $hidden[0] ? self::groupNotFound() : self::_notFound();
        }
    }

    /**
     * The first group that assertGroupsSeen() refuses, and which record of it is
     * hidden. A group comes before a master node, as a missing group does: the
     * database refuses that one before any check.
     *
     * @param int[] $groupIDs The groups. An ID below 1 means no group.
     *
     * @return array{0: string, 1: int}|null `storagegroup` or `storagenode`, and
     *   the group
     */
    public static function hiddenGroup(array $groupIDs): ?array
    {
        $groupIDs = array_unique(self::positiveIntIds($groupIDs));
        if (!$groupIDs || !self::canHidePlace()) {
            return null;
        }
        foreach ($groupIDs as $groupID) {
            if (!self::_isSeen('storagegroup', $groupID)) {
                return ['storagegroup', $groupID];
            }
        }
        foreach ($groupIDs as $groupID) {
            $nodeID = StorageNode::groupMasterID($groupID);
            if (null !== $nodeID && !self::_isSeen('storagenode', $nodeID)) {
                return ['storagenode', $groupID];
            }
        }
        return null;
    }

    /** The refusal of a storage group that is missing or hidden. */
    public static function groupNotFound(?\Throwable $e = null): \RuntimeException
    {
        return new \RuntimeException(_('This storage group was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND, $e);
    }

    /** Did the last refused write name a storage group that does not exist? */
    public static function isGroupMissing(): bool
    {
        return 0 === strcasecmp('nfsGroups', (string)(PDODB::$foreignKeyViolation['parent'] ?? ''));
    }

    /**
     * Refuse the delete of storage groups when it would move an image or a
     * snapin to a default group that the user cannot see, or whose master node
     * the user cannot see (#4165). An item in no group uses the lowest one.
     *
     * @param int[] $groupIDs The groups that go.
     *
     * @throws \RuntimeException code 409
     *
     * @return void
     */
    public static function assertGroupsDeletable(array $groupIDs): void
    {
        $groupIDs = array_unique(self::positiveIntIds($groupIDs));
        if (!$groupIDs || !self::canHidePlace() || null === self::hiddenGroup([self::defaultGroupID($groupIDs)])) {
            return;
        }
        $in = implode(',', $groupIDs);
        // An item in no group moves too when the default group goes. An edition
        // uses the files of its owner, so it is in no group.
        $inAGroup = in_array(self::defaultGroupID(), $groupIDs, true) ? '' : " AND EXISTS (SELECT 1 FROM `%2\$s` WHERE `%3\$s` = `%1\$s`)";
        // The item can be hidden from the user, so the text does not say which.
        foreach ([
            'image' => ['images', 'imageID', ' AND `imageWimSourceID` IS NULL', _('Images would lose their last storage group. Put them in another storage group first. If you do not find them, ask an administrator.')],
            'snapin' => ['snapins', 'sID', '', _('Snapins would lose their last storage group. Put them in another storage group first. If you do not find them, ask an administrator.')]
        ] as $class => list($items, $key, $where, $text)) {
            list($table, $item, $group) = self::LINKS[$class];
            if (RowSnapshot::rows(
                "SELECT 1 FROM `$items` WHERE NOT EXISTS (SELECT 1 FROM `$table` WHERE `$item` = `$key` AND `$group` NOT IN ($in))"
                . $where . sprintf($inAGroup, $key, $table, $item) . ' LIMIT 1'
            )) {
                throw new \RuntimeException($text, HTTPResponseCodes::HTTP_CONFLICT);
            }
        }
    }

    /**
     * Refuse a restore from Recently Deleted when no storage group of the item
     * came back and the user cannot see the default one, or its master node
     * (#4165). A group that the item had is no new place, so it is not checked.
     *
     * @param string $class    The restored type.
     * @param int    $id       The restored item.
     * @param array  $snapshot The saved copy.
     *
     * @throws \RuntimeException code 409
     *
     * @return void
     */
    public static function assertRestoredPlace(string $class, int $id, array $snapshot): void
    {
        if (!isset(self::LINKS[$class]) || !self::canHidePlace()) {
            return;
        }
        list($table, $item) = self::LINKS[$class];
        if (empty($snapshot['tables'][$table])
            || RowSnapshot::rows("SELECT 1 FROM `$table` WHERE `$item` = :id LIMIT 1", [':id' => $id])
        ) {
            return;
        }
        if (null !== self::hiddenGroup([self::defaultGroupID()])) {
            throw new \RuntimeException(
                _('Not restored: none of its storage groups can be used now.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }

    /**
     * assertGroupsSeen() for every storage group of an image or a snapin.
     *
     * @param int    $id    The image or the snapin.
     * @param string $class `image` or `snapin`.
     *
     * @throws \RuntimeException code 404
     *
     * @return void
     */
    public static function assertItemSeen(int $id, string $class = 'image'): void
    {
        if (self::canHidePlace()) {
            self::assertGroupsSeen(self::groupsAndMaster($id, $class)[0]);
        }
    }

    /**
     * Run a write of a page that can move images or snapins, and refuse it as
     * assertPlacesSeen() does. A group that does not exist gets the answer of a
     * hidden one.
     *
     * @param int[]    $ids   The items that the write can move.
     * @param callable $write The write. It can run again after a deadlock.
     * @param string   $class `image` or `snapin`.
     *
     * @throws \Exception
     *
     * @return void
     */
    public static function writePlaces(array $ids, callable $write, string $class = 'image'): void
    {
        PDODB::$foreignKeyViolation = null;
        try {
            if (!self::canHidePlace()) {
                $write();
            } else {
                self::$DB->retryTransaction(static function () use ($ids, $write, $class): void {
                    $before = self::places($ids, $class);
                    $write();
                    self::assertPlacesSeen($before);
                });
            }
        } catch (\Exception $e) {
            if (self::isGroupMissing()) {
                throw self::groupNotFound($e);
            }
            if (!$e instanceof \PDOException || !self::canHidePlace()) {
                throw $e;
            }
            // The driver's text names the SQL, so it goes to the log.
            Problem::logInternal($e, "$class storage groups");
            throw new ServerFault(
                'snapin' === $class
                    ? _('The storage groups of the snapin were not changed.')
                    : _('The storage groups of the image were not changed.'),
                0,
                $e
            );
        }
    }

    /**
     * Run the write of a Storage Groups tab. Two writes of the same image or
     * snapin run one after the other, so they never leave two primary groups.
     *
     * It goes inside writePlaces(), which can have a transaction open already.
     *
     * @param int      $id     The image or the snapin.
     * @param callable $write  The write. It gets the IDs of the associated
     *                         groups, and can run again after a deadlock.
     * @param string   $failed What the user sees after a database error.
     * @param string   $class  `image` or `snapin`.
     *
     * @throws \Exception
     *
     * @return void
     */
    public static function writeGroups(int $id, callable $write, string $failed, string $class = 'image'): void
    {
        $isInner = self::$DB->hasActiveTransaction();
        try {
            self::$DB->retryTransaction(static function () use ($id, $write, $class): void {
                $write(self::_lockGroups($id, $class));
            });
        } catch (\PDOException $e) {
            // The transaction of writePlaces() is gone: it runs everything again.
            if ($isInner && PDODB::askedToRestart($e)) {
                throw $e;
            }
            // The driver's text names the SQL, so it goes to the log.
            Problem::logInternal($e, "$class storage groups");
            throw new ServerFault($failed, 0, $e);
        }
    }

    /**
     * Lock an image or a snapin and its storage groups until the COMMIT.
     *
     * @param int    $id    The image or the snapin.
     * @param string $class `image` or `snapin`.
     *
     * @throws \PDOException
     *
     * @return int[] The associated groups, lowest first.
     */
    private static function _lockGroups(int $id, string $class): array
    {
        $bind = [':id' => $id];
        RowSnapshot::rows(
            'snapin' === $class
                ? 'SELECT `sID` FROM `snapins` WHERE `sID` = :id FOR UPDATE'
                : 'SELECT `imageID` FROM `images` WHERE `imageID` = :id FOR UPDATE',
            $bind
        );
        list($table, $item, $group, $primary) = self::LINKS[$class];
        $read = "SELECT `$group` AS `g`, `$primary` AS `p` FROM `$table` WHERE `$item` = :id ORDER BY `$group`";
        $now = RowSnapshot::rows("$read FOR UPDATE", $bind);
        // A transaction that read before the lock still sees the old rows in
        // each plain read, and save() makes those. MariaDB can refuse that with
        // error 1020. Do the same everywhere, so that the work runs again.
        if (RowSnapshot::rows($read, $bind) !== $now) {
            $e = new \PDOException('The storage groups changed since the transaction began.');
            $e->errorInfo = ['HY000', 1020, $e->getMessage()];
            throw $e;
        }
        return array_map('intval', array_column($now, 'g'));
    }

    /** Can a storage group or a node be hidden from the user? */
    public static function canHidePlace(): bool
    {
        return Authorization::mayRefuseObject('storagegroup') || Authorization::mayRefuseObject('storagenode');
    }

    /**
     * The pools that a new image can go to, the default one first. The `id` of
     * the default is null when it has no record.
     *
     * @param int $groupID The storage group of the image.
     * @param int $nodeID  The master node of that group.
     *
     * @return array<int, array{id: ?int, path: string, default: bool}> empty
     *   when the user cannot see the group or the node
     */
    public static function imagePools(int $groupID, int $nodeID): array
    {
        if (!self::_isSeen('storagegroup', $groupID) || !self::_isSeen('storagenode', $nodeID)) {
            return [];
        }
        return array_map(static function (array $pool): array {
            return ['id' => $pool['id'], 'path' => $pool['path'], 'default' => $pool['default']];
        }, self::_newImageChoices($nodeID));
    }

    /**
     * The pools of a node that a new image can go to: the default one, then each
     * other one that is on and has a UUID, the lowest ID first.
     *
     * @return array<int, array<string, mixed>> rows of StoragePaths::poolRows()
     */
    private static function _newImageChoices(int $nodeID): array
    {
        $first = [];
        $others = [];
        foreach (StoragePaths::poolRows($nodeID, false) as $pool) {
            if ($pool['default']) {
                $first[] = $pool;
            } elseif ($pool['enabled'] && '' !== (string)$pool['filesystemUUID']) {
                $others[] = $pool;
            }
        }
        return array_merge($first, $others);
    }

    /**
     * The pool that is recorded for an image on a node, or null.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The node.
     *
     * @return int|null
     */
    public static function assignedPool(int $imageID, int $nodeID): ?int
    {
        return StoragePaths::assignedPool($imageID, $nodeID);
    }

    /**
     * The facts of some folders of a node, in the shape of PoolReader::read().
     *
     * A read asks for all recorded folders of the node too, because its answer
     * takes the place of the one that was kept.
     *
     * @param StorageNode $node  The node.
     * @param string[]    $paths The folders.
     * @param bool        $fresh True always asks the node. False takes the answer
     *                           of the last minute when it has these folders.
     *
     * @return array
     */
    public static function facts(StorageNode $node, array $paths, bool $fresh): array
    {
        $name = self::_name($node);
        $read = static function () use ($node, $paths): array {
            return PoolReader::read($node, array_values(array_unique(array_merge(self::_recorded($node), $paths))));
        };
        if ($fresh) {
            return MetricsCache::remember($name, 0, self::WAIT, $read);
        }
        $answer = MetricsCache::remember($name, self::KEEP, self::WAIT, $read);
        if (self::_hasPaths($answer, $paths)) {
            return $answer;
        }
        return MetricsCache::remember($name, 0, self::WAIT, static function () use ($name, $paths, $read): array {
            // Another reader can have asked for the same folders in the wait.
            $kept = MetricsCache::last($name);
            $isNew = null !== $kept && abs(time() - $kept['at']) < self::KEEP;
            return $isNew && self::_hasPaths($kept, $paths) ? $kept : $read();
        });
    }

    /**
     * The answer that was read last, of any age, or null. It starts nothing.
     *
     * @param StorageNode $node The node.
     *
     * @return array|null
     */
    public static function lastFacts(StorageNode $node): ?array
    {
        return MetricsCache::last(self::_name($node));
    }

    /**
     * What a user reads for a reason that there are no facts.
     *
     * @param string $why The reason.
     *
     * @return string Empty for an unknown reason
     */
    public static function whyText(string $why): string
    {
        $texts = [
            'nokey' => _('This server has no key to read storage folders. Run the installer on this server.'),
            'address' => _('Enter the IP address of this node on the General tab, then run its installer.'),
            'hung' => _('This folder does not answer. Check its disk on the node.'),
            'nouuid' => _('FOG cannot read a filesystem UUID for this folder. Check the filesystem of its disk on the node.'),
            'nohostkey' => _('Run the installer on this node. If its node key waits for approval, approve it first.'),
            'hostkey' => _('The SSH host key of this node changed. Run the installer on this node, if you expected that.'),
            'refused' => _('Run the installer on this node. If that does not help, allow key sign-in for its storage account in sshd, and check `AuthorizedKeysFile` and `ForceCommand`.'),
            'unreachable' => _('The node does not answer over SSH.'),
            'badanswer' => _('The node gave no usable answer. Run the installer on this node.')
        ];
        return $texts[$why] ?? '';
    }

    /**
     * What an answer means for one pool. The first match wins: disabled,
     * unknown, notmounted, notready, notexported, belowminimum, ready.
     *
     * The node's own folder works with no recorded UUID, as a symbolic link and
     * without a pool export. So those are not judged for it.
     *
     * @param array      $pool   `path`, `own`, `filesystemUUID`, `enabled` and
     *                           `minFree`, as in a row of the pool list.
     * @param array|null $answer The whole answer of facts() or lastFacts(), null
     *                           when nothing was read yet.
     *
     * @return array{key: string, why: ?string, problem: ?string, detail: ?string, at: ?int, total: ?int, used: ?int, free: ?int, exported: ?bool}
     */
    public static function state(array $pool, ?array $answer): array
    {
        $state = [
            'key' => 'unknown', 'why' => null, 'problem' => null, 'detail' => null, 'at' => $answer['at'] ?? null,
            'total' => null, 'used' => null, 'free' => null, 'exported' => null
        ];
        if (!$pool['enabled']) {
            return ['key' => 'disabled'] + $state;
        }
        if (null === $answer) {
            return $state;
        }
        $path = rtrim((string)$pool['path'], '/');
        $facts = $answer['facts'][$pool['path']] ?? $answer['facts'][$path] ?? null;
        if (null === $facts) {
            return ['why' => $answer['why'] ?? 'badanswer'] + $state;
        }
        if (isset($facts['hung'])) {
            return ['why' => 'hung'] + $state;
        }
        if ('' === $facts['realpath']) {
            return ['key' => 'notmounted'] + $state;
        }
        $uuid = strtolower((string)$pool['filesystemUUID']);
        if ('' === $facts['uuid'] && !($pool['own'] && '' === $uuid)) {
            return ['why' => 'nouuid'] + $state;
        }
        // The folder is on another disk, so its space is not the space of the pool.
        if ('' !== $uuid && strtolower($facts['uuid']) !== $uuid) {
            return ['key' => 'notmounted'] + $state;
        }
        foreach (['total', 'used', 'free'] as $key) {
            $state[$key] = $facts[$key];
        }
        if (!$pool['own']) {
            $state['exported'] = self::_isExported($path, $facts);
        }
        if (!$pool['own'] && $facts['realpath'] !== $path) {
            $state['problem'] = 'link';
        } elseif (!$pool['own'] && '' === $uuid) {
            $state['problem'] = 'uuid';
        } elseif (!$facts['owned']) {
            $state['problem'] = 'owner';
        } elseif (!$facts['writable']) {
            $state['problem'] = 'writable';
        } elseif (!$facts['dev']) {
            $state['problem'] = 'dev';
        }
        if (null !== $state['problem']) {
            $state['key'] = 'notready';
        } elseif (!$pool['own'] && !($state['exported'] && $facts['marks'])) {
            $state['key'] = 'notexported';
        } elseif (null !== $facts['free'] && $facts['free'] < (int)$pool['minFree']) {
            $state['key'] = 'belowminimum';
        } else {
            $state['key'] = 'ready';
        }
        return $state;
    }

    /**
     * Why a pool takes no new image data: its free space is below its minimum.
     *
     * Only a known value refuses. When the free space is not known, one line
     * goes to the log and the work goes on. So it is on a storage node that
     * sends to another node: only the main server has the key to read there.
     *
     * The minimum is a threshold, not a reservation. Two captures at once can
     * both pass, and then use the space.
     *
     * Ask it once, before the work starts. Never ask it for a delete, a deploy,
     * a landing or a transfer that runs.
     *
     * @param StorageNode $node   The node.
     * @param int|null    $poolID The pool, null for the node's own folder.
     *
     * @return string|null null when the data can go there
     */
    public static function spaceRefusal(StorageNode $node, ?int $poolID): ?string
    {
        $why = '';
        $pool = null;
        try {
            foreach (StoragePaths::poolRows((int)$node->get('id'), false) as $row) {
                if (null === $poolID ? $row['own'] : $poolID === $row['id']) {
                    $pool = $row;
                    break;
                }
            }
            if (null === $pool || $pool['minFree'] < 1) {
                return null;
            }
            if (FosTlsPin::ownsHost((string)$node->get('ip'))) {
                $free = static::diskFree($pool['path']);
            } else {
                // The caller chose this pool, so its switch does not count here.
                $state = self::state(['enabled' => true] + $pool, self::facts($node, [$pool['path']], false));
                $free = $state['free'] ?? false;
                $why = $state['why'] ?? ('notmounted' === $state['key'] ? $state['key'] : '');
            }
        } catch (\PDOException $error) {
            $free = false;
            $why = $error->getMessage();
        }
        if (false === $free) {
            self::logFault(sprintf(
                'Free space of storage pool %s on storage node %d is not known, so its minimum stops nothing now%s',
                $pool['path'] ?? (string)$poolID,
                (int)$node->get('id'),
                '' === $why ? '' : ': ' . $why
            ));
            return null;
        }
        return $free >= $pool['minFree'] ? null : sprintf(
            _('The storage pool %1$s has %2$s free, and its minimum is %3$s.'),
            $pool['path'],
            self::formatByteSize($free),
            self::formatByteSize($pool['minFree'])
        );
    }

    /** spaceRefusal() for a reader who may not see the storage node. */
    public static function shortSpaceText(): string
    {
        return _('The storage pool of this image is below its minimum free space.');
    }

    /**
     * spaceRefusal() for a copy of an image to a node.
     *
     * @param Image $image  The image.
     * @param int   $nodeID The node that gets the copy.
     *
     * @throws \RuntimeException when the image has no usable place there
     *
     * @return array{text: string, log: string, isNews: bool}|null null when the
     *   copy can start. Store and show `text`. `log` has the path and the numbers,
     *   for the service log only. `isNews` is true once an hour for each pool:
     *   write a line then.
     */
    public static function copySpaceRefusal(Image $image, int $nodeID): ?array
    {
        $node = new StorageNode($nodeID);
        $poolID = StoragePaths::capturePlacement($image, $node);
        $refusal = static::spaceRefusal($node, $poolID);
        if (null === $refusal) {
            return null;
        }
        $key = $nodeID . '|' . (int)$poolID;
        $isNews = time() - (self::$_refusedAt[$key] ?? 0) >= self::LOG_EVERY;
        if ($isNews) {
            self::$_refusedAt[$key] = time();
        }
        return ['text' => self::shortSpaceText(), 'log' => $refusal, 'isNews' => $isNews];
    }

    /**
     * The free bytes of the disk of a folder of this machine, false when they
     * cannot be read. A test overrides it.
     *
     * @param string $path The folder.
     *
     * @return float|false
     */
    protected static function diskFree(string $path)
    {
        return @disk_free_space($path);
    }

    /**
     * The node, when the user has the permission and can see it.
     *
     * assertPermission() and not assertActorPermission(): a call with no user
     * is refused too.
     *
     * @throws \Exception code 403 with no permission, 404 for a hidden node
     */
    private static function _node(int $nodeID, string $permission): StorageNode
    {
        Authorization::assertPermission($permission);
        $node = new StorageNode($nodeID);
        if (!self::_isSeen('storagenode', $nodeID) || !$node->isValid()) {
            throw self::_notFound();
        }
        return $node;
    }

    /** Can the user see this record? objectInScope() allows an ID below 1. */
    private static function _isSeen(string $class, int $id): bool
    {
        return $id > 0 && Authorization::objectInScope($class, $id);
    }

    /** A hidden node and one that is not there read the same. */
    private static function _notFound(): \RuntimeException
    {
        return new \RuntimeException(_('This storage node was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
    }

    /** What stays on the node until its installer runs. */
    private static function _exportNotice(): string
    {
        return _('The folder stays exported over NFS until you run the FOG installer again on this node. Do that before you unmount the disk.');
    }

    /**
     * Write the audit row of a change. With no row the exception rolls the
     * change back.
     */
    private static function _audit(string $type, StorageNode $node, string $permission, string $text): void
    {
        $audit = Audit::recordAside(
            [
                'type' => $type,
                'subjectType' => 'storagenode',
                'subjectID' => (int)$node->get('id'),
                'subjectLabel' => (string)$node->get('name'),
                'permission' => $permission,
                'outcome' => Audit::ALLOWED,
                'renderable' => 1,
                'text' => $text
            ]
        );
        if (!$audit) {
            throw new \RuntimeException(_('The audit log could not be written. Nothing was changed.'));
        }
    }

    /**
     * The state() of a pool, with an overlap of its folder.
     *
     * An overlap with another folder comes from the records, so it needs no
     * answer (#4122). It adds to the state and hides nothing: `detail` always has
     * the sentence, and `problem` and the key change only when nothing worse is
     * known. A pool with an overlap is never ready.
     *
     * @param array<string, mixed> $pool     A row of StoragePaths::poolRows().
     * @param array|null           $answer   What facts() or lastFacts() gave.
     * @param array<int, string>   $overlaps What StoragePaths::overlapsOf() gave.
     *
     * @return array<string, mixed>
     */
    private static function _stateWithOverlap(array $pool, ?array $answer, array $overlaps): array
    {
        $state = self::state($pool, $answer);
        $text = $overlaps[(int)$pool['id']] ?? null;
        if (null !== $text) {
            $state['detail'] = $text;
            $state['problem'] = $state['problem'] ?? 'overlap';
            if (!in_array($state['key'], ['disabled', 'unknown', 'notmounted'], true)) {
                $state['key'] = 'notready';
            }
        }
        return $state;
    }

    /**
     * The rows of listing(), with the states that an answer gives.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function _withStates(int $nodeID, ?array $answer): array
    {
        $overlaps = StoragePaths::overlapsOf($nodeID);
        return array_map(static function (array $row) use ($answer, $overlaps): array {
            return $row + ['state' => self::_stateWithOverlap($row, $answer, $overlaps)];
        }, StoragePaths::poolRows($nodeID, true));
    }

    /**
     * A minimum of free bytes. '' or 1.5 is refused, not read as another number.
     *
     * @param mixed $value
     *
     * @throws \RuntimeException code 400
     */
    public static function minFree($value): int
    {
        $bytes = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
            : false;
        if (false === $bytes) {
            throw new \RuntimeException(self::minFreeText(), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        return $bytes;
    }

    /**
     * The rules for a new folder, in the order in which add() refuses.
     *
     * StoragePaths::addPool() asks again, under its locks, what another request
     * can change in the meantime.
     *
     * @return array{facts: ?array, problems: array<int, array{code: int, text: string}>, needsShared: bool, folder: array<string, bool>, ownUuid: ?string}
     *   `folder` is the answer of _folderProblems().
     */
    private static function _look(StorageNode $node, string $path, bool $sharedFilesystem): array
    {
        $looked = ['facts' => null, 'problems' => [], 'needsShared' => false, 'folder' => [], 'ownUuid' => null];
        $refuse = static function (int $code, string $text) use (&$looked): void {
            $looked['problems'][] = ['code' => $code, 'text' => $text];
        };
        if (NodeWrites::active()) {
            $refuse(HTTPResponseCodes::HTTP_CONFLICT, _('Storage pools must be added on the main server.'));
        }
        if ((int)$node->get('isExternal')) {
            $refuse(HTTPResponseCodes::HTTP_CONFLICT, _('A NAS storage node has one storage folder only.'));
        }
        $path = rtrim($path, '/');
        if (!StoragePaths::isPoolPath($path)) {
            $refuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                _('Enter a full path of letters, digits, spaces and the characters . _ - with no . or .. folder.')
            );
        }
        if ($looked['problems']) {
            // The node cannot have this folder, so there is nothing to ask it.
            return $looked;
        }
        if (SyncPathRules::isPoolAliasPath($path)) {
            $refuse(HTTPResponseCodes::HTTP_BAD_REQUEST, _('This folder name is reserved for the NFSv4 exports of FOG.'));
        }
        $root = rtrim((string)$node->get('path'), '/');
        $isOwn = StoragePaths::isUnrecordedOwn($path, $root, array_slice(self::_recorded($node), 1));
        $stores = [];
        if (!$isOwn) {
            $isSystem = in_array('.ssh', explode('/', $path), true);
            foreach (SyncPathRules::DENIED as $denied) {
                $isSystem = $isSystem || StoragePaths::overlaps($path, $denied);
            }
            if ($isSystem) {
                $refuse(HTTPResponseCodes::HTTP_BAD_REQUEST, _('A storage pool cannot be a system folder, or a folder in one or above one.'));
            } elseif (StorageNode::isProgramPath($path)) {
                $refuse(HTTPResponseCodes::HTTP_BAD_REQUEST, _('A storage pool cannot be a folder that FOG uses for its own files, or a folder in one or above one.'));
            }
            $machine = StoragePaths::machineStores((int)$node->get('id'), $path);
            $stores = $machine['stores'];
            foreach ($machine['problems'] as $text) {
                $refuse(HTTPResponseCodes::HTTP_CONFLICT, $text);
            }
        }
        $answer = self::facts($node, array_merge([$path], array_column($stores, 'path')), true);
        $facts = $answer['facts'][$path] ?? null;
        $looked['facts'] = $facts;
        $why = null === $facts || !$answer['home'] ? $answer['why'] ?? 'badanswer' : null;
        if (isset($facts['hung'])) {
            $why = 'hung';
        }
        if (null !== $why) {
            $refuse(HTTPResponseCodes::HTTP_CONFLICT, self::whyText($why));
            return $looked;
        }
        $looked['ownUuid'] = StoragePaths::normalizeUuid((string)($answer['facts'][(string)$node->get('path')]['uuid'] ?? ''));
        foreach ($stores as $store) {
            // A link of another store can lead to this folder. With no facts
            // nobody knows. A folder that is not there has facts, with no path.
            $real = $answer['facts'][$store['path']]['realpath'] ?? null;
            if (null === $real) {
                $refuse(HTTPResponseCodes::HTTP_CONFLICT, StoragePaths::unreadText($store, (int)$node->get('id')));
                break;
            }
            if ('' !== $real && StoragePaths::overlaps($path, $real) && !StoragePaths::overlaps($path, $store['path'])) {
                $refuse(HTTPResponseCodes::HTTP_CONFLICT, StoragePaths::overlapText($path, $store, (int)$node->get('id')));
                break;
            }
        }
        $folder = self::_folderProblems($path, $facts, (string)$answer['home'], $isOwn, (string)$node->get('user'));
        foreach (array_keys($folder) as $text) {
            $refuse(HTTPResponseCodes::HTTP_CONFLICT, $text);
        }
        $looked['folder'] = $folder;
        if (!$isOwn && '' !== $facts['realpath']) {
            $text = self::_sharedText($facts, $answer, $stores);
            $looked['needsShared'] = null !== $text;
            if (null !== $text && !$sharedFilesystem) {
                $refuse(HTTPResponseCodes::HTTP_CONFLICT, $text);
            }
            $text = StoreClash::poolRefusal((int)$node->get('id'), $path);
            if (null !== $text) {
                $refuse(HTTPResponseCodes::HTTP_CONFLICT, $text);
            }
        }
        return $looked;
    }

    /**
     * What is wrong with the folder itself.
     *
     * @param string $path  The folder.
     * @param array  $facts Its facts.
     * @param string $home  The home folder of the storage account.
     * @param bool   $isOwn True for the node's own folder. It can be a link.
     * @param string $user  The storage account of the node.
     *
     * @return array<string, bool> what the user reads => whether the command that
     *   makes the folder and gives it to the storage account ends it
     */
    private static function _folderProblems(string $path, array $facts, string $home, bool $isOwn, string $user): array
    {
        if ('' === $facts['realpath']) {
            return [_('This folder is not on the storage node. Make it first.') => true];
        }
        $problems = [];
        if (!$isOwn && $facts['realpath'] !== $path) {
            $problems[_('This folder is a symbolic link, or is under one. Enter the real path.')] = false;
        }
        if (null === StoragePaths::normalizeUuid($facts['uuid'])) {
            $problems[self::whyText('nouuid')] = false;
        }
        if (StoragePaths::overlaps($path, $home) || StoragePaths::overlaps($facts['realpath'], $home)) {
            $problems[sprintf(
                _('A storage pool cannot be the home folder of the storage account %s, or a folder in it or above it.'),
                $user
            )] = false;
        }
        if (!$facts['owned']) {
            $problems[sprintf(_('The storage account %s does not own this folder. Change the owner on the node.'), $user)] = true;
        }
        if (!$facts['writable']) {
            $problems[sprintf(_('The storage account %s cannot write to this folder.'), $user)] = !$facts['owned'];
        }
        if (!$facts['dev']) {
            $problems[sprintf(
                _('This folder has no usable dev folder. Make a folder dev in it that the storage account %s owns and can write to.'),
                $user
            )] = true;
        }
        return $problems;
    }

    /**
     * What a user reads when a folder is on the disk of / or of another store.
     *
     * @param array $facts  The facts of the folder.
     * @param array $answer The whole answer of facts().
     * @param array $stores As StoragePaths::machineStores() gives them.
     *
     * @return string|null null when it has a disk of its own
     */
    private static function _sharedText(array $facts, array $answer, array $stores): ?string
    {
        $isShared = static function (?array $other) use ($facts): bool {
            return ('' !== $facts['uuid'] && 0 === strcasecmp($facts['uuid'], (string)($other['uuid'] ?? '')))
                || ('' !== (string)$facts['target'] && $facts['target'] === ($other['target'] ?? ''));
        };
        if ($isShared($answer['root'])) {
            return _('This folder is on the disk of /. Mount the disk first, or confirm that you want a folder on this disk.');
        }
        foreach ($stores as $store) {
            if ($isShared($answer['facts'][$store['path']] ?? null)) {
                return sprintf(
                    _('This folder is on the disk of the folder %s. Mount the disk first, or confirm that you want a folder on this disk.'),
                    $store['path']
                );
            }
        }
        return null;
    }

    /** Does the node export the folder and its dev? */
    private static function _isExported(string $path, array $facts): bool
    {
        if (null !== $facts['etab']) {
            return StoragePaths::hasExportPair($path, implode("\n", $facts['etab']));
        }
        // The script writes a space of showmount as exports(5) does.
        $mountd = str_replace('\\040', ' ', implode("\n", $facts['showmount']));
        return StoragePaths::hasExportPair($path, implode("\n", $facts['poolexports']))
            && StoragePaths::hasMountdPair($path, $mountd);
    }

    /** The name of the kept answer of a node. */
    private static function _name(StorageNode $node): string
    {
        return 'pool-facts-' . (int)$node->get('id');
    }

    /**
     * The folders that FOG has for a node: its own one and each pool, also a
     * disabled one.
     *
     * @return string[]
     */
    private static function _recorded(StorageNode $node): array
    {
        $st = self::$DB->link()->prepare('SELECT `snpPath` FROM `storageNodePaths` WHERE `snpNodeID` = ? ORDER BY `snpID`');
        $st->execute([(int)$node->get('id')]);
        return array_merge([(string)$node->get('path')], array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /** Did an answer come from a read that asked for all of these folders? */
    private static function _hasPaths(array $answer, array $paths): bool
    {
        return !array_diff_key(array_flip($paths), $answer['facts']);
    }
}
