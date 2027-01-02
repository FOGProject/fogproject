<?php
/**
 * Shared per-item file scanning for images and snapins.
 *
 * PHP version 7.4+
 *
 * @category FOGItemScanner
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Router\Route;

/**
 * Shared per-item file scanning for images and snapins.
 *
 * ImageSize and SnapinHash do the same walk: find everything this node is
 * the primary group for, look at the file on disk, and write what it finds
 * back onto the record. Only the last step genuinely differs -- one records
 * a size, the other a sha512 and a size.
 *
 * Sharing them is not tidiness. The duplication had already cost something
 * real: ImageSize checks file_exists()/is_readable() before touching the
 * file and records a zero when it is gone, and SnapinHash never grew that
 * guard. So a snapin whose file had been deleted or whose storage was
 * unmounted went straight into hash_file(), which returns false with a
 * warning, and false was then SAVED -- an empty hash on the record, which
 * the client compares against and fails. One body means the guard exists
 * once and covers both.
 *
 * ImageSize also read its own GLOBALENABLED setting twice in a row, on
 * consecutive lines. That is what duplicated code looks like after a few
 * years of edits.
 *
 * WHAT A SUBCLASS SUPPLIES. The data is a table; see descriptor(). The
 * messages stay as literal _() calls in the subclass, because gettext
 * extracts msgids from the source text -- a string built at runtime is
 * never translated and never reaches the .pot. The per-item work is a
 * method, because it is the one part that is genuinely different code.
 *
 * @category FOGItemScanner
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class FOGItemScanner extends FOGService
{
    /**
     * ImageSize and SnapinHash write the item rows: the main server only
     * (#2999).
     *
     * @var bool
     */
    protected static $masterOnly = true;
    /**
     * Is the service globally enabled.
     *
     * @var int
     */
    private static $_scanOn = 0;
    /**
     * Everything that differs between the scanners, as one table.
     *
     * Required keys:
     *   prefix        settings-key prefix, e.g. 'IMAGESIZE'
     *   dev           default console device
     *   zzz           default sleep, seconds
     *   route         route class for the item, e.g. 'image'
     *   model         model class name, unqualified
     *   nodePathField storage node column holding the directory
     *   itemFileField item column holding the path below that directory
     *   msg           disabled, starting, finding, none, found, plural,
     *                 singular, tail, trying, getting
     *
     * @return array
     */
    abstract protected function descriptor();
    /**
     * The items this group's copy is the one to scan for: the group is the
     * one replication copies them from. One query for the whole group.
     *
     * @param int $groupID The storage group.
     *
     * @return int[]
     */
    abstract protected function sourceItemIDs(int $groupID): array;
    /**
     * Records what the file on disk says.
     *
     * Called only once the file is known to exist and be readable.
     *
     * @param object $item     The item row.
     * @param string $filepath The file.
     *
     * @return void
     */
    abstract protected function updateItem($item, $filepath);
    /**
     * Records that the file is not there.
     *
     * @param object $item The item row.
     *
     * @return void
     */
    abstract protected function clearItem($item);
    /**
     * Reads one descriptor key, or dies saying which one is missing.
     *
     * A typo in the table is otherwise a silent null: the wrong settings
     * key reads as "unset" and the daemon falls back to a default, and an
     * empty route name asks the API for a class called "". Neither looks
     * like a bug in a log.
     *
     * @param string $key The key.
     * @param string $sub Optional key inside msg.
     *
     * @return mixed
     */
    protected function d($key, $sub = '')
    {
        $desc = $this->descriptor();
        if (!array_key_exists($key, $desc)) {
            throw new \Exception(
                sprintf(
                    'Scanner descriptor for %s has no "%s"',
                    static::class,
                    $key
                )
            );
        }
        if ('' === $sub) {
            return $desc[$key];
        }
        if (!array_key_exists($sub, (array)$desc[$key])) {
            throw new \Exception(
                sprintf(
                    'Scanner descriptor for %s has no "%s.%s"',
                    static::class,
                    $key,
                    $sub
                )
            );
        }
        return $desc[$key][$sub];
    }
    /**
     * The fully-qualified model class.
     *
     * Qualified rather than relying on the global compatibility alias,
     * which only exists once the class has been loaded -- and nothing
     * here guarantees that it has been.
     *
     * The bucket is named rather than taken from __NAMESPACE__: the
     * models live in FOG\Items and this class lives in FOG\Service, so
     * before Move 2 the two happened to coincide in a flat tree and no
     * longer do. Building a COLLABORATOR's name from the CALLER's
     * namespace is the mistake; it produced FOG\Service\Image.
     *
     * @return string
     */
    protected function modelClass()
    {
        return 'FOG\\Items\\' . $this->d('model');
    }
    /**
     * Initializes the scanner.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $prefix = $this->d('prefix');
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting(
            [
                $prefix . 'DEVICEOUTPUT',
                $prefix . 'LOGFILENAME',
                static::$sleeptime
            ]
        );
        static::$log = self::serviceLogFile($prefix . 'LOGFILENAME', $log);
        // GH-497: the log is not deleted on start. Rotation is handled by
        // FOGService, so a restart no longer throws away the evidence of
        // whatever made the admin restart the service.
        static::$dev = (
            $dev ?
            $dev :
            $this->d('dev')
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            $this->d('zzz')
        );
    }
    /**
     * The one pass over every group this node masters.
     *
     * @return void
     */
    private function _commonOutput()
    {
        try {
            // Re-read every pass: a daemon must notice the setting being
            // turned off without needing a restart.
            self::$_scanOn = (int) self::getSetting(
                $this->d('prefix') . 'GLOBALENABLED'
            );
            if (self::$_scanOn < 1) {
                throw new \Exception($this->d('msg', 'disabled'));
            }
            // This machine may master no group at all (a NAS or a separate
            // storage node masters every group). That is no longer the end of
            // the pass: a remote master can still be measured below.
            $localNodes = [];
            try {
                $localNodes = $this->checkIfNodeMaster();
            } catch (\Exception $e) {
                self::outall(
                    sprintf(
                        ' * %s',
                        $e->getMessage()
                    )
                );
            }
            // The items the local pass took. The remote pass does not take
            // them again: a group with a local and a remote master would
            // otherwise read one item twice.
            $scanned = [];
            foreach ($localNodes as $StorageNode) {
                $scanned = array_merge(
                    $scanned,
                    $this->_scanGroup($StorageNode)
                );
            }
            if ($this->scansRemoteMasters()) {
                // Local ids include any node the CHECK_NODE_MASTERS hook
                // added, so a hooked-in master is not scanned twice.
                $localIDs = [];
                foreach ($localNodes as $StorageNode) {
                    $localIDs[] = $StorageNode->id;
                }
                $masterIDs = (array)Route::getIds(
                    'storagenode',
                    [
                        'isMaster' => 1,
                        'isEnabled' => 1
                    ]
                );
                // A master at one of this machine's own addresses is local
                // even when checkIfNodeMaster() failed on it (a stored
                // password sealed under another key makes the node load as
                // invalid). Without this the remote pass would SFTP to this
                // machine.
                if ([] !== $masterIDs) {
                    self::getIPAddress();
                }
                foreach ($masterIDs as $masterID) {
                    if (self::isLocalNode($masterID)) {
                        $localIDs[] = $masterID;
                    }
                }
                $remoteIDs = self::remoteMasterIDs($masterIDs, $localIDs);
                foreach ($remoteIDs as $remoteID) {
                    $this->_scanRemoteGroup($remoteID, $scanned);
                }
            }
            self::outall(
                sprintf(
                    ' * %s.',
                    _('Completed')
                )
            );
        } catch (\Exception $e) {
            self::outall(
                sprintf(
                    ' * %s',
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * Scans everything one storage group is primary for.
     *
     * @param object $StorageNode The node we are master of.
     *
     * @return int[] The ids of the items it took.
     */
    private function _scanGroup($StorageNode)
    {
        $myStorageGroupID = $StorageNode->storagegroupID;
        // getItem(), not indiv(): a miss answers with null here rather than
        // exiting the daemon child outright. Refs #907.
        $StorageGroup = Route::getItem(
            'storagegroup',
            $myStorageGroupID
        );
        if (!$StorageGroup) {
            self::outall(
                sprintf(
                    ' * %s: %d',
                    _('Skipping, no such storage group'),
                    $myStorageGroupID
                )
            );
            return [];
        }
        self::outall(
            sprintf(
                ' * %s.',
                $this->d('msg', 'starting')
            )
        );
        self::outall(
            sprintf(
                ' * %s: %d. %s: %s',
                _('We are group ID'),
                $StorageGroup->id,
                _('We are group name'),
                $StorageGroup->name
            )
        );
        self::outall(
            sprintf(
                ' * %s: %d. %s: %s',
                _('We are node ID'),
                $StorageNode->id,
                _('We are node name'),
                $StorageNode->name
            )
        );
        $scanned = [];
        foreach ($this->_groupItems($myStorageGroupID) as $Item) {
            $this->_scanItem($StorageNode, $Item);
            $scanned[] = (int)$Item->id;
        }
        return $scanned;
    }
    /**
     * The items the local pass did not take.
     *
     * Pure, so it can be tested without a database.
     *
     * @param array $items   The item rows of a remote master's group.
     * @param array $scanned The item ids the local pass took.
     *
     * @return array
     */
    public static function unscannedItems(array $items, array $scanned)
    {
        return array_values(
            array_filter(
                $items,
                static function ($item) use ($scanned) {
                    return !in_array((int)$item->id, $scanned, true);
                }
            )
        );
    }
    /**
     * Finds the items one storage group is responsible for.
     *
     * Shared by the local pass and the remote pass, so both pick the same
     * items for a group.
     *
     * @param int $myStorageGroupID The group.
     *
     * @return array The item rows, empty when there are none.
     */
    private function _groupItems($myStorageGroupID)
    {
        self::outall(
            sprintf(
                ' * %s %s %s',
                $this->d('msg', 'finding'),
                _('with this group'),
                _('as its primary group')
            )
        );
        $itemIDs = $this->sourceItemIDs((int)$myStorageGroupID);
        $itemIDs = Route::getIds(
            $this->d('route'),
            [
                'id' => $itemIDs,
                'isEnabled' => 1
            ]
        );
        $count = count($itemIDs ?: []);
        if ($count < 1) {
            self::outall(
                sprintf(
                    ' * %s.',
                    $this->d('msg', 'none')
                )
            );
            return [];
        }
        self::outall(
            sprintf(
                ' * %s %d %s %s.',
                _('Found'),
                $count,
                (
                    $count != 1 ?
                    $this->d('msg', 'plural') :
                    $this->d('msg', 'singular')
                ),
                $this->d('msg', 'tail')
            )
        );
        return Route::getList(
            $this->d('route'),
            ['id' => $itemIDs]
        );
    }
    /**
     * The ids of master nodes that are not this machine.
     *
     * Pure, so it can be tested without a database. A node this machine
     * masters is scanned by the local pass and must not be scanned again.
     *
     * @param array $masterIDs Every enabled master node id.
     * @param array $localIDs  The ids of the nodes this machine masters.
     *
     * @return int[] Integers, unique, sorted.
     */
    public static function remoteMasterIDs(array $masterIDs, array $localIDs)
    {
        $local = array_map('intval', $localIDs);
        $remote = array_diff(array_map('intval', $masterIDs), $local);
        $remote = array_values(array_unique($remote));
        sort($remote);
        return $remote;
    }
    /**
     * Does this scanner also measure groups mastered by another machine.
     *
     * @return bool
     */
    protected function scansRemoteMasters()
    {
        return false;
    }
    /**
     * Records one item from a remote master over SFTP.
     *
     * No-op by default: only a scanner that opts in through
     * scansRemoteMasters() implements it.
     *
     * @param object $ssh         The connected FOGSSH.
     * @param object $StorageNode The remote master node.
     * @param object $item        The item row.
     *
     * @return void
     */
    protected function updateItemRemote($ssh, $StorageNode, $item)
    {
    }
    /**
     * The nodes to read from when a remote master does not answer, the lowest
     * ID first. None by default.
     *
     * @param \FOG\Items\StorageNode $master The master.
     *
     * @return \FOG\Items\StorageNode[]
     */
    protected function standIns($master): array
    {
        return [];
    }
    /**
     * Whether a node of standIns() has the files of the master for an item.
     *
     * @return bool
     */
    protected function isOnOneStore($master, $other, $item): bool
    {
        return false;
    }
    /**
     * Scans everything one remote master's group is primary for.
     *
     * The remote master is another FOG storage node or a NAS with no FOG
     * software, so its files cannot be read from this machine's disk. They are
     * read over SFTP with the node's own credentials, as a capture does.
     *
     * @param int   $nodeID  The remote master node id.
     * @param array $scanned The item ids the local pass took.
     *
     * @return void
     */
    private function _scanRemoteGroup($nodeID, array $scanned)
    {
        $StorageNode = new \FOG\Items\StorageNode($nodeID);
        self::outall(
            sprintf(
                ' * %s: %s',
                _('Scanning remote master'),
                $StorageNode->get('name')
            )
        );
        $items = self::unscannedItems(
            $this->_groupItems($StorageNode->get('storagegroupID')),
            $scanned
        );
        if (!$StorageNode->sftpConnect(self::$FOGSSH)) {
            $why = self::$FOGSSH->failureText('');
            self::outall(
                sprintf(
                    ' * %s',
                    sprintf(
                        _('Cannot connect to %s over SFTP, skipping its group'),
                        $StorageNode->get('name')
                    )
                ) . ('' === $why ? '' : ': ' . $why)
            );
            $this->_scanStandIns($StorageNode, $items);
            return;
        }
        $this->_scanOver($StorageNode, $items);
    }
    /**
     * Reads each item that another node has on the store of a master that does
     * not answer.
     *
     * @param \FOG\Items\StorageNode $master The master.
     * @param array                  $items  The items of its group.
     *
     * @return void
     */
    private function _scanStandIns($master, array $items): void
    {
        foreach ($this->standIns($master) as $other) {
            $shared = array_filter($items, function ($Item) use ($master, $other): bool {
                return $this->isOnOneStore($master, $other, $Item);
            });
            if ([] === $shared) {
                continue;
            }
            if (!$other->sftpConnect(self::$FOGSSH)) {
                $why = self::$FOGSSH->failureText('');
                self::outall(
                    sprintf(
                        ' * %s',
                        sprintf(_('Cannot connect to %s over SFTP'), $other->get('name'))
                    ) . ('' === $why ? '' : ': ' . $why)
                );
                continue;
            }
            self::outall(
                sprintf(
                    ' * %s',
                    sprintf(
                        _('%s is read for the images that it has on the same image store'),
                        $other->get('name')
                    )
                )
            );
            $this->_scanOver($other, $shared);
            $items = array_diff_key($items, $shared);
        }
    }
    /**
     * Reads items over the open SFTP session of a node, and closes it.
     *
     * @param object $reader The node.
     * @param array  $items  The items.
     *
     * @return void
     */
    private function _scanOver($reader, array $items): void
    {
        try {
            foreach ($items as $Item) {
                self::outall(
                    sprintf(
                        ' * %s: %s, %s: %d',
                        $this->d('msg', 'trying'),
                        $Item->name,
                        _('ID'),
                        $Item->id
                    )
                );
                try {
                    $this->updateItemRemote(self::$FOGSSH, $reader, $Item);
                } catch (\Exception $e) {
                    // Writes nothing: the item keeps its last known value.
                    self::outall(
                        sprintf(
                            ' * %s',
                            sprintf(
                                _('Cannot read %s over SFTP, keeping its last known value'),
                                $Item->name
                            )
                        )
                    );
                }
            }
        } finally {
            self::$FOGSSH->disconnect();
        }
    }
    /**
     * The file of an item on a node.
     *
     * The whole stored path, as deploy reads it: an image can be in a
     * subfolder, and its last part alone names another folder (#4366).
     *
     * @param string $root   The node's folder for this kind of item.
     * @param string $stored The path the item row holds.
     *
     * @return string|null null for an empty path or one with a `..` part
     */
    protected function itemFile(string $root, string $stored): ?string
    {
        $rel = trim($stored, '/');
        if ('' === $rel || in_array('..', explode('/', $rel), true)) {
            return null;
        }
        return sprintf('/%s/%s', trim($root, '/'), $rel);
    }
    /**
     * Scans one item's file.
     *
     * @param object $StorageNode The node holding the file.
     * @param object $Item        The item row.
     *
     * @return void
     */
    private function _scanItem($StorageNode, $Item)
    {
        $field = $this->d('itemFileField');
        self::outall(
            sprintf(
                ' * %s: %s, %s: %d',
                $this->d('msg', 'trying'),
                $Item->name,
                _('ID'),
                $Item->id
            )
        );
        try {
            $root = $this->itemRoot($StorageNode, $Item);
        } catch (\RuntimeException $error) {
            self::outall(sprintf(' | %s: %s', $Item->name, $error->getMessage()));
            return;
        }
        $filepath = $this->itemFile(
            $root,
            (string)$Item->{$field}
        );
        // The guard SnapinHash never had. Without it hash_file() on a
        // missing file returns false, and false was saved -- an empty hash
        // on the record, which the client then compares against.
        if (null === $filepath
            || !file_exists($filepath)
            || !is_readable($filepath)
        ) {
            self::outall(
                sprintf(
                    '| %s: %s',
                    $Item->name,
                    _('Path is unavailable')
                )
            );
            $this->clearItem($Item);
            return;
        }
        self::outall(
            sprintf(
                ' * %s: %s.',
                $this->d('msg', 'getting'),
                $Item->name
            )
        );
        $this->updateItem($Item, $filepath);
    }

    /**
     * The directory on the local node that owns this item.
     *
     * @param object $node The serialized local node record.
     * @param object $item The scanner's item row.
     * @return string
     */
    protected function itemRoot($node, $item): string
    {
        return (string)$node->{$this->d('nodePathField')};
    }
    /**
     * Runs the service.
     *
     * @return void
     */
    public function serviceRun()
    {
        $this->_commonOutput();
        parent::serviceRun();
    }
}
