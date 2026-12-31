<?php
/**
 * Multicast task generator/finder
 *
 * PHP version 7.4+
 *
 * @category MulticastTask
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\Image;
use FOG\Items\ImagePartitionType;
use FOG\Items\MulticastSession;
use FOG\Items\NodeAddress;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\ImageArchiveManager;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;

/**
 * Multicast task generator/finder
 *
 * @category MulticastTask
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastTask extends FOGService
{
    /**
     * How long a new session with no task is left alone, in seconds.
     */
    const NEW_SESSION_GRACE = 60;
    /**
     * senderExitCode() of a sender for which no process was ever made. Below
     * -1, which means "could not be determined".
     *
     * @var int
     */
    const NOT_STARTED = -2;
    /**
     * Whether a session was created under NEW_SESSION_GRACE seconds ago.
     * starttime is written in FOG's time zone by niceDate(), so it is read
     * back the same way. An empty or unreadable time is not new.
     *
     * @param mixed $starttime The stored starttime.
     * @param int   $now       The current Unix time.
     *
     * @return bool
     */
    private static function _justCreated($starttime, int $now)
    {
        $age = MulticastSession::startAge($starttime, $now);
        return null !== $age && $age >= 0 && $age < self::NEW_SESSION_GRACE;
    }
    /**
     * Gets all the multicast tasks
     *
     * @param string $root            root to look for items
     * @param int    $myStorageNodeID this services storage id
     * @param string|array $queuedStates The queued states.
     *
     * @return array
     */
    public static function getAllMulticastTasks(
        $root,
        $myStorageNodeID,
        $queuedStates
    ) {
        // getItem(), not indiv(): a miss answers with null here rather than
        // exiting the forked daemon child outright. Refs #907.
        $StorageNode = Route::getItem(
            'storagenode',
            $myStorageNodeID
        );
        if (!$StorageNode) {
            return;
        }
        self::$HookManager->processEvent(
            'CHECK_NODE_MASTER',
            [
                'StorageNode' => &$StorageNode,
                // Short name: plugins receive this through the hook and
                // compare it against a bare class name.
                'FOGServiceClass' => self::shortName(__CLASS__)
            ]
        );
        $isMaster = (bool)$StorageNode->isMaster;
        // Which sessions this node lists (#2892). A session pinned to this
        // node (nodeID), in any group, is this node's to send, master or
        // not: it is a site node's. The group's sessions with no node and no
        // parent are the master's, as they always were. A split child whose
        // node was deleted (nodeID NULL, parentID set) belongs to neither.
        // isMaster is read after the CHECK_NODE_MASTER hook, so a node that
        // Location promoted lists the group's sessions as a master does.
        $siteSessions = [];
        if (1 === (int)($StorageNode->isEnabled ?? 0)) {
            $siteSessions = Route::getList(
                'multicastsession',
                [
                    'stateID' => $queuedStates,
                    'nodeID' => (int)$myStorageNodeID
                ]
            );
        }
        if (!$isMaster && !$siteSessions) {
            return;
        }
        // The interface udp-sender binds. Two sources can answer this and
        // they disagree in practice, so the precedence is deliberate.
        //
        // The routing table wins. It answers "which device owns the address
        // receivers reach this node at", which is definitionally the one to
        // send from. The node's own Interface field (ngmInterface) is an
        // unvalidated string that, until now, nothing ever read -- it is
        // written onto every session as msInterface and then dropped -- so
        // it has been free to drift since install time with no feedback.
        // The reference server has 'enp0s31f6' recorded for a node whose
        // address lives on 'eno2'; honoring it outright would have broken
        // multicast on installs that work today. A field nothing reads is a
        // field nobody maintains, so it is demoted to a fallback for the
        // case the routing lookup genuinely cannot answer -- a VIP, a bond,
        // an address with no matching kernel route -- where the sender
        // previously launched with no --interface at all and silently chose
        // its own. Mismatches are logged rather than acted on, so a stale
        // value becomes visible instead of staying invisible. Refs #908.
        //
        // An IPv6 node is the exception: its address IS the interface value
        // udp-sender is given (--interface takes an address), and the IPv4
        // routing lookup cannot answer for it. getCMD() reads the session's
        // family from this value.
        $resolvedIP = self::resolveHostname($StorageNode->ip);
        $nodeIP = self::canonicalIP($resolvedIP);
        $nodeIsV6 = self::isIPv6($nodeIP);
        $Interface = $nodeIsV6
            ? $nodeIP
            : self::getMasterInterface($resolvedIP);
        // Said once per node, not every tick. This is re-derived on every
        // pass, so logging unconditionally writes a line every sleep
        // interval for as long as the field stays stale -- some 8,600 a day
        // on the reference server. Keyed on the pair so a genuine change
        // still reports. Same shape as the claim notice in 886966fa7.
        static $mismatchNoted = [];
        $configuredInterface = trim((string)($StorageNode->interface ?? ''));
        if (!$nodeIsV6
            && $Interface
            && $configuredInterface
            && $configuredInterface !== $Interface
        ) {
            $noted = $configuredInterface . '|' . $Interface;
            if (($mismatchNoted[$myStorageNodeID] ?? null) !== $noted) {
                $mismatchNoted[$myStorageNodeID] = $noted;
                self::outall(
                    sprintf(
                        ' | ' . _('Ignoring configured interface %s; %s routes over %s'),
                        $configuredInterface,
                        $StorageNode->ip,
                        $Interface
                    )
                );
            }
        }
        if (!$Interface) {
            $Interface = $configuredInterface;
        }
        $myStorageGroupID = $StorageNode->storagegroupID;
        $primaryIP = $StorageNode->ip;
        $nodeName = $StorageNode->name ?? $primaryIP;
        unset($StorageNode);
        // Scope sessions to the group this node actually serves. This used
        // to be an unscoped Route::active('multicastsession'), so every
        // master evaluated every session and the only thing standing between
        // two groups and two udp-senders on one session was whether both
        // happened to hold the image file -- which replication makes likely.
        $Tasks = [];
        if ($isMaster) {
            foreach (Route::getList(
                'multicastsession',
                [
                    'stateID' => $queuedStates,
                    'storagegroupID' => $myStorageGroupID
                ]
            ) as $Session) {
                // A session pinned to a site node, or split from a parent,
                // is not the master's to send (#2892).
                if (!empty($Session->nodeID) || !empty($Session->parentID)) {
                    continue;
                }
                $Tasks[$Session->id] = $Session;
            }
        }
        foreach ($siteSessions as $Session) {
            $Tasks[$Session->id] = $Session;
        }
        $NewTasks = [];
        foreach ($Tasks as $Task) {
            $find = ['msID' => $Task->id];
            $taskIDs = Route::getIds(
                'multicastsessionassociation',
                $find,
                'taskID'
            );
            // udp-sender waits for this many receivers before transmitting,
            // so it must be the number expected to join, not merely the
            // number that happen to have joined by the time the daemon first
            // sees the session. Using the joined count alone made a named
            // session start as soon as its early arrivals connected, which
            // is exactly the straggler that sessclients exists to wait for.
            $count = max(
                count($taskIDs ?: []),
                (int)$Task->sessclients
            );
            // The list row carries a display time. Read the stored start for
            // the new-session grace period when there are no receivers yet.
            if ($count < 1 && self::_justCreated(
                (new MulticastSession($Task->id))->get('starttime'),
                time()
            )) {
                // Host::createImagePackage() saves a new session before its
                // task joins it (#2892). Canceling it in that gap would leave
                // the task in a canceled session; wait for the next cycle.
                continue;
            }
            if ($count < 1) {
                MulticastSessionWrites::cancelEmpty(
                    (int)$Task->id,
                    (int)self::getCancelledState(),
                    (int)$myStorageNodeID
                );
                self::outall(
                    _('Task not created as there are no associated Tasks')
                );
                self::outall(
                    _('Or there was no number defined for joining session')
                );
                continue;
            }
            // A site child (#2892) sends once for the whole family: its
            // sender waits for the live hosts of the parent and of every
            // child, because the hosts that have not booted yet may still
            // move into it. A child with no host of its own was canceled
            // above, so this never keeps an empty one.
            if ((int)$Task->parentID > 0) {
                $count = max(
                    $count,
                    count(MulticastSession::familyTaskIDs((int)$Task->parentID))
                );
            }
            $session = new MulticastSession($Task->id);
            $archive = null;
            if (null !== $session->archiveGeneration()) {
                try {
                    $archive = $session->archivedSource((int)$myStorageNodeID, 0, true);
                    // The path only. A missing copy waits below, as a missing
                    // image does; startTask() checks where the path leads.
                    $fullPath = rtrim($archive['root'], '/') . '/' . $archive['path'];
                } catch (ArchivePreparing $error) {
                    // A normal wait: the next pass looks again.
                    continue;
                } catch (DeployRefused $error) {
                    $failed = (new ImageArchiveManager())->deploymentFailed('session', (int)$Task->id);
                    // A store that is not mounted can come back, so the
                    // session waits as long as it does for a missing image.
                    // A database fault says nothing about the store, and a
                    // running sender has its files open.
                    if (!$failed
                        && ((int)$session->get('senderpid') > 0
                        || $error->getPrevious() instanceof \PDOException
                        || !$session->mayEndWithoutImage((int)$myStorageNodeID))
                    ) {
                        self::_noteSession(_('Session %1$d (%2$s) cannot start: %3$s'), $Task, $error->getMessage());
                        continue;
                    }
                    // Nothing prepares a failed source again, so the session
                    // can never start. End it as a failed sender's session
                    // ends: its hosts, its port and its slot are released.
                    self::_noteSession(
                        $failed
                            ? _('Session %1$d (%2$s): the archived generation could not be prepared; canceling the session')
                            : _('Session %1$d (%2$s): the archived generation is still unavailable after the maximum wait; canceling the session'),
                        $Task
                    );
                    if (!MulticastSessionWrites::cancel($session)) {
                        self::_noteSession(_('Session %1$d (%2$s) could not be canceled'), $Task);
                    }
                    continue;
                }
                $osID = (int)$archive['settings']['osID'];
            } else {
                // An invalid or incompatible image prevents only its own
                // session from starting. Refs #907, #3029 and ADR 0011.
                $imageModel = new Image($Task->image);
                if (!$imageModel->isValid()) {
                    self::outall(
                        sprintf(
                            ' | ' . _('Image %s for session %s is missing or invalid; skipping'),
                            $Task->image,
                            $Task->name
                        )
                    );
                    continue;
                }
                $osID = $imageModel->get('osID');
                $reason = ImagingEngine::refusal($imageModel, true);
                if ('' !== $reason) {
                    self::outall(' | ' . $reason);
                    continue;
                }
                // The clients read the partition files from the pool of the
                // image (BootMenuBase::taskKernelArgs()), so send from it.
                try {
                    $placement = StoragePaths::placement($imageModel, new StorageNode((int)$myStorageNodeID), true);
                } catch (\PDOException $error) {
                    self::logFault($error->getMessage());
                    continue;
                } catch (\RuntimeException $error) {
                    // No path: the session waits and ends as one whose image
                    // is missing. A running sender stays listed, so the
                    // manager sees when it stops.
                    self::_noteSession(_('Session %1$d (%2$s) cannot start: %3$s'), $Task, $error->getMessage());
                    if ((int)$session->get('senderpid') < 1
                        && !$session->mayEndWithoutImage((int)$myStorageNodeID)
                    ) {
                        continue;
                    }
                    $placement = null;
                }
                $fullPath = null === $placement ? '' : sprintf(
                    '%s/%s',
                    $placement['managed'] ? rtrim($placement['path'], '/') : $root,
                    $Task->logpath
                );
            }
            // A missing path can be a mount that comes back, so the session
            // waits as long as its sender would. After that it goes on to the
            // manager, which ends it. See mayEndWithoutImage() for which
            // node may do that.
            if ('' !== $fullPath && !file_exists($fullPath)
                && !$session->mayEndWithoutImage((int)$myStorageNodeID)
            ) {
                self::outall(
                    sprintf(
                        ' | ' . _('Session %d (%s): unable to find the image path %s; skipping'),
                        (int)$Task->id,
                        $Task->name,
                        $fullPath
                    )
                );
                continue;
            }
            // Decoded once: it picks the interface and goes to the sender.
            $family = (int)($Task->family ?? NodeAddress::FAMILY_AUTO);
            $sessionInterface = self::sessionInterface(
                $Task,
                $family,
                $myStorageNodeID,
                $nodeName,
                $primaryIP,
                $Interface,
                $configuredInterface
            );
            if (null === $sessionInterface) {
                continue;
            }
            $sender = new self(
                $Task->id,
                $Task->name,
                $Task->port,
                $fullPath,
                $sessionInterface,
                $count,
                $archive['settings']['imageTypeID'] ?? $Task->isDD,
                $osID,
                ($Task->clients == -2 ? 1 : 0),
                $taskIDs,
                $myStorageNodeID,
                $family
            );
            if (null !== $archive) {
                $sender->_applyArchive($archive['settings']);
            }
            $NewTasks[] = $sender;
        }
        return array_filter($NewTasks);
    }
    /**
     * The interface udp-sender sends one session from (#2152).
     *
     * The session's IP family decides, per session. Auto (0) keeps the
     * node's interface, chosen once per pass as before. IPv6 sends from the
     * node's IPv6 literal itself, as an IPv6 node does. IPv4 looks the
     * device up by the IPv4 literal, with the node's Interface field as the
     * fallback, as an IPv4 node does. When the node has no address in the
     * family the session does not start: null, and one log line per session
     * and family, not one every pass.
     *
     * @param object $Task                the multicast session row
     * @param int    $family              the session's decoded msFamily
     * @param int    $nodeID             this storage node's id
     * @param string $nodeName            this storage node's name
     * @param string $primaryIP           this storage node's primary address
     * @param string $autoInterface       the interface for an Auto session
     * @param string $configuredInterface the node's Interface field
     *
     * @return string|null
     */
    protected static function sessionInterface(
        $Task,
        $family,
        $nodeID,
        $nodeName,
        $primaryIP,
        $autoInterface,
        $configuredInterface
    ) {
        static $familyNoted = [];
        if (!NodeAddress::isFamily($family)) {
            return $autoInterface;
        }
        $familyIP = self::nodeAddressForFamily($nodeID, $primaryIP, $family);
        if ('' === $familyIP) {
            if (($familyNoted[$Task->id] ?? null) !== $family) {
                $familyNoted[$Task->id] = $family;
                self::outall(
                    sprintf(
                        ' | ' . _('Session %s not started: storage node %s has no IPv%d address'),
                        $Task->name,
                        $nodeName,
                        $family
                    )
                );
            }
            return null;
        }
        if (NodeAddress::FAMILY_IPV6 === $family) {
            return $familyIP;
        }
        $device = self::getMasterInterface($familyIP);
        if ($device) {
            return $device;
        }
        // The nodeAddresses row the literal came from may name its device.
        // A literal that is the primary address, or a resolved name, has no
        // row, so this reads nothing for it.
        foreach ((array)Route::getIds(
            'nodeaddress',
            ['storagenodeID' => (int)$nodeID, 'address' => $familyIP],
            'interface'
        ) as $rowInterface) {
            if ('' !== trim((string)$rowInterface)) {
                return trim((string)$rowInterface);
            }
        }
        return $configuredInterface;
    }
    /**
     * The address of this session's sender, for the early-start probe.
     *
     * The same literal sessionInterface() chose the interface by (#2152):
     * the node's address in the session's family. An Auto session keeps the
     * primary address, resolved as before. '' when the node has no address
     * in the family, which startIfAllConnected() treats as "do not probe".
     *
     * @param string $primary the node's primary address (ngmHostname)
     *
     * @return string
     */
    public function senderIP($primary)
    {
        if (!NodeAddress::isFamily($this->_intFamily)) {
            return self::resolveHostname($primary);
        }
        return self::nodeAddressForFamily(
            $this->_intNodeID,
            $primary,
            $this->_intFamily
        );
    }
    /**
     * Shell printf format for the identity header that prefixes every
     * multicast stream.
     *
     * udpcast carries no metadata: the server chains one udp-sender per
     * image file on a shared portbase, the client opens one udp-receiver
     * per file it expects, and the Nth receiver gets the Nth stream. If
     * the two ever fall out of step -- a client that reboots mid-session,
     * or one whose receiver opens after a sender has already given up on
     * it -- every partition after that point is restored from the wrong
     * stream. partclone objects only when the target partition is smaller
     * than the source; when it is larger the wrong filesystem is written
     * and the deploy reports success (issue #1742).
     *
     * So each stream is introduced by a fixed 128-byte record naming the
     * image file it carries, and FOS refuses a stream whose name is not
     * the one it asked for. Fixed width because the client reads the
     * header with a single dd before it opens the decompressor, and a
     * count of bytes is the only thing a pipe lets it read without
     * consuming payload.
     *
     * 7 bytes of tag, 120 of left-justified name, one newline. Names are
     * image file basenames, far short of 120.
     *
     * @var string
     */
    const STREAM_HEADER_FORMAT = 'FOGMC1 %-120s\n';
    /**
     * Byte width of STREAM_HEADER_FORMAT once expanded. FOS reads exactly
     * this many bytes, so the two must move together.
     *
     * The width belongs to the record VERSION, because nothing on the wire
     * carries it: a FOGMC1 record is 128 bytes, on this side and on FOS's.
     * So changing the width means changing the magic as well. A client that
     * meets a version it does not read refuses and names it; one that meets
     * an unannounced width reads the wrong number of bytes and fails
     * somewhere inside the decompressor instead. fos issue #179.
     *
     * @var int
     */
    const STREAM_HEADER_BYTES = 128;
    /**
     * Reduces a chunked image filename to the stem the client's glob
     * collapses to: d1p4.img.007 and sys.img.000 both name streams the
     * client asks for as d1p4.img* and sys.img.*.
     *
     * Only ever applied where the emitting branch knows the stream is a
     * concatenation or the image is split -- rec.img.000 and rec.img.001
     * are whole partitions under the legacy layouts and keep their names.
     *
     * @param string $basename image file basename
     *
     * @return string
     */
    private static function _streamStem($basename)
    {
        return preg_replace('#\.[0-9]{3,}$#', '', $basename);
    }
    /**
     * Session ID
     *
     * @var int
     */
    private $_intID;
    /**
     * The session name
     *
     * @var string
     */
    private $_strName;
    /**
     * The session port
     *
     * @var int
     */
    private $_intPort;
    /**
     * The session image
     *
     * @var string
     */
    private $_strImage;

    /** @var int|null Format of the verified archived source. */
    private $_archiveFormat;

    /** @var int|null Partition choice of the verified archived source. */
    private $_archivePartition;
    /**
     * The session interface to use
     *
     * @var string
     */
    private $_strEth;
    /**
     * The number of clients
     *
     * @var int
     */
    private $_intClients;
    /**
     * The sessions task ids
     *
     * @var array
     */
    private $_taskIDs;
    /**
     * The sessions image type
     *
     * @var int
     */
    private $_intImageType;
    /**
     * The sessions osid
     *
     * @var int
     */
    private $_intOSID;
    /**
     * Is this session a joined session
     *
     * @var bool
     */
    private $_isNameSess;
    /**
     * The exit code of a sender that did not run right after its start, or
     * null for one that did. A task the manager refuses before startTask(),
     * for an odd port for example, never had a sender.
     *
     * @var int|null
     */
    private $_startExit = self::NOT_STARTED;
    /**
     * Has this sender's transfer start been written to the session?
     *
     * @var bool
     */
    private $_transferRecorded = false;
    /**
     * The multicast session class
     *
     * @var MulticastSession|null
     */
    private $_MultiSess;
    /**
     * The storage node this task's sender belongs to
     *
     * @var int
     */
    private $_intNodeID = 0;
    /**
     * The session's IP family (msFamily, #2152)
     *
     * NodeAddress::FAMILY_AUTO, written as its value: a constant default
     * would load NodeAddress for every task, which the harness tests of
     * getCMD() build without a model layer.
     *
     * @var int
     */
    private $_intFamily = 0;
    /**
     * This tasks process reference
     *
     * @var resource
     */
    public $procRef;
    /**
     * This tasks process piped info
     *
     * @var resource
     */
    public $procPipes;
    /**
     * Initializes the task so multicast man can process
     *
     * @param int    $id        the id
     * @param string $name      the name
     * @param int    $port      the port
     * @param string $image     the image
     * @param string $eth       the interface
     * @param int    $clients   the number of clients
     * @param int    $imagetype the image type
     * @param int    $osid      the os id
     * @param bool   $nameSess  the named session
     * @param array  $taskIDs   the task ids
     * @param int    $nodeID    the storage node owning this sender
     * @param int    $family    the session's IP family (#2152);
     *                          0 is NodeAddress::FAMILY_AUTO
     *
     * @return void
     */
    public function __construct(
        $id = '',
        $name = '',
        $port = '',
        $image = '',
        $eth = '',
        $clients = '',
        $imagetype = '',
        $osid = '',
        $nameSess = '',
        $taskIDs = '',
        $nodeID = 0,
        $family = 0
    ) {
        parent::__construct();
        $this->_intID = $id;
        $this->_strName = $name;
        // The port stored on the session is authoritative. This used to be
        // overridden with FOG_MULTICAST_PORT_OVERRIDE, which forced every
        // concurrent session onto one portbase; that setting is now a pool
        // allocated from at session creation, so re-reading it here would
        // both undo the allocation and fail outright on a list.
        $this->_intPort = $port;
        $this->_strImage = $image;
        $this->_strEth = $eth;
        $this->_intClients = $clients;
        $this->_intImageType = $imagetype;
        $this->_intOSID = $osid;
        $this->_isNameSess = $nameSess;
        $this->_taskIDs = $taskIDs;
        $this->_intNodeID = (int)$nodeID;
        $this->_intFamily = (int)$family;
        $this->_MultiSess = new MulticastSession($this->getID());
    }
    /**
     * Get session clients
     *
     * @return bool
     */
    public function getSessClients()
    {
        return $this->_MultiSess->get('clients') == 0;
    }
    /**
     * Is this a named session
     *
     * @return bool
     */
    public function isNamedSession()
    {
        return (bool)$this->_isNameSess;
    }
    /**
     * Is the named session finished?
     *
     * @return bool
     */
    public function isNamedSessionFinished()
    {
        return (
            $this->isNamedSession() &&
            $this->getSessClients() &&
            !$this->isRunning($this->procRef)
        );
    }
    /**
     * Returns the task ids
     *
     * @return array
     */
    public function getTaskIDs()
    {
        return $this->_taskIDs;
    }
    /**
     * Returns the id
     *
     * @return int
     */
    public function getID()
    {
        return $this->_intID;
    }
    /**
     * Returns the name
     *
     * @return string
     */
    public function getName()
    {
        return $this->_strName;
    }
    /**
     * Returns the image path
     *
     * @return string
     */
    public function getImagePath()
    {
        return $this->_strImage;
    }
    /**
     * Returns the image type
     *
     * @return int
     */
    public function getImageType()
    {
        return $this->_intImageType;
    }
    /**
     * Returns the image's storage format
     *
     * Formats 2, 4 and 6 are the "Split 200MiB" options
     * (imagemanagement.page.php:155-206) -- the same three FOS tests for
     * when it decides to restore a partition with a "<name>*" glob rather
     * than an exact filename. Mirroring the client's own condition is
     * deliberate: this bug class comes from the two ends disagreeing about
     * which files make up a partition.
     *
     * @return int
     */
    public function getImageFormat()
    {
        return $this->_archiveFormat ?? (int)(new Image($this->_MultiSess->get('image')))->get('format');
    }
    /**
     * Returns the client count
     *
     * @return int
     */
    public function getClientCount()
    {
        return $this->_intClients;
    }
    /**
     * Returns the port
     *
     * @return int
     */
    public function getPortBase()
    {
        return $this->_intPort;
    }
    /**
     * Returns the interface
     *
     * @return string
     */
    public function getInterface()
    {
        return $this->_strEth;
    }
    /**
     * Returns the os id
     *
     * @return int
     */
    public function getOSID()
    {
        return $this->_intOSID;
    }
    /**
     * Returns the udpcast log file
     *
     * @return string
     */
    public function getUDPCastLogFile()
    {
        // FOG_LOG_DIR rather than the SERVICE_LOG_PATH globalSetting, for the
        // reason spelled out in FOGService::__construct(): the setting is a
        // record of where the installer put the logs, not a second control
        // over it. This file has to land beside the other service logs or the
        // log viewer cannot reach it.
        $file = self::serviceLogFile(
            'MULTICASTLOGFILENAME',
            self::getSetting('MULTICASTLOGFILENAME'),
            rtrim(FOG_LOG_DIR, DS) . DS
        );
        return $this->altLog = $file . '.udpcast.' . $this->getID();
    }
    /**
     * The master node of the group this session streams from.
     *
     * The session's own group, not the image's: a group deploy split by
     * storage group makes a session in each group (#2313), and the sender
     * runs on that group's master, so its bitrate and hello interval are the
     * ones that apply. A session saved with no valid group falls back to the
     * image's group, which is where every session used to be made.
     *
     * A session pinned to a site node (nodeID, #2892) is sent by that node,
     * so its bitrate and hello interval are the ones that apply.
     *
     * @return object
     */
    private function _senderMaster()
    {
        // siteNode() needs the node enabled too, as every other reader does.
        $SiteNode = $this->_MultiSess->siteNode();
        if ($SiteNode) {
            return $SiteNode;
        }
        $StorageGroup = new StorageGroup(
            $this->_MultiSess->get('storagegroupID')
        );
        if (!$StorageGroup->isValid()) {
            $StorageGroup = (new Image($this->_MultiSess->get('image')))
                ->getStorageGroup();
        }
        return $StorageGroup->getMasterStorageNode();
    }
    /**
     * Returns the bitrate max
     *
     * @return string
     */
    public function getBitrate()
    {
        return $this->_senderMaster()->get('bitrate');
    }
    /**
     * Returns the rexmit-hello-interval
     *
     * @return string
     */
    public function getHelloInterval()
    {
        return $this->_senderMaster()->get('helloInterval');
    }
    /**
     * The partition choice recorded with an archived generation.
     *
     * The boot line sends FOS the same one (BootMenuBase::taskKernelArgs()),
     * so the sender and the client agree on the files.
     *
     * @param array $settings The capture settings of the generation.
     *
     * @return int|null Null when none is recorded: the image's Current one.
     */
    private static function _recordedPartition(array $settings): ?int
    {
        return isset($settings['imagePartitionTypeID'])
            ? (int)(new ImagePartitionType((int)$settings['imagePartitionTypeID']))->get('type')
            : null;
    }
    /**
     * Sends what an archived generation recorded, not the image's Current.
     *
     * @param array $settings The capture settings of the generation.
     *
     * @return void
     */
    private function _applyArchive(array $settings): void
    {
        $this->_archiveFormat = (int)($settings['format'] ?? 0);
        $this->_archivePartition = self::_recordedPartition($settings);
        $this->_intImageType = (int)($settings['imageTypeID'] ?? $this->_intImageType);
        $this->_intOSID = (int)($settings['osID'] ?? 0);
    }
    /**
     * Returns the partition id to be cloned, 0 for all
     *
     * @return int
     */
    public function getPartitions()
    {
        if (null !== $this->_archivePartition) {
            return $this->_archivePartition;
        }
        // getItem(), not indiv(): a session whose image was deleted while it
        // was running used to exit the daemon child here. 0 is the same
        // answer a whole-disk image gives -- send every file -- which is the
        // conservative one when the partition cannot be determined. Refs #907.
        $Image = Route::getItem(
            'image',
            $this->_MultiSess->get('image')
        );
        if (!$Image) {
            return 0;
        }
        return (int)$Image->imagepartitiontype->type;
    }
    /**
     * Returns the max timeout setting
     *
     * @return int
     */
    public function getMaxwait()
    {
        return (int)$this->getSess()->get('maxwait');
    }
    /**
     * Returns the session class
     *
     * @return object
     */
    public function getSess()
    {
        return $this->_MultiSess;
    }
    /**
     * Returns the storage node this task would send from.
     *
     * Exposed so the manager can compare it against the session's recorded
     * sender owner before starting a second sender for it.
     *
     * @return int
     */
    public function getNodeID()
    {
        return $this->_intNodeID;
    }
    /**
     * Records a partition image file, if that is what it is.
     *
     * A partition captured in a "Split 200MiB" format is on disk as
     * <name>.000, <name>.001 ... and never as a bare <name>. The extension
     * test here used to be an exact 'img', and sscanf('d1p1.img.000',
     * 'd1p%d.%s') yields 'img.000', so every chunk of every split
     * partition was silently dropped and the partition was never
     * transmitted at all. The list holds one entry per partition -- the
     * base name -- and the send loop expands it back into the chunks, the
     * way FOS does with its "<name>*" glob. Refs #898.
     *
     * @param array  $filelist the list being built
     * @param string $filename the on-disk filename
     * @param string $ext      the extension sscanf pulled off it
     * @param bool   $split    whether the image is in a split format
     *
     * @return void
     */
    private function _addPartFile(&$filelist, $filename, $ext, $split)
    {
        if ($ext === 'img') {
            $filelist[] = $filename;
            return;
        }
        if (!$split || !preg_match('/^img\.[0-9]+$/', (string)$ext)) {
            return;
        }
        $base = preg_replace('/\.[0-9]+$/', '', $filename);
        if (!in_array($base, (array)$filelist, true)) {
            $filelist[] = $base;
        }
    }
    /**
     * Returns the LV image filenames a dNpM.lvm sidecar names, in sidecar
     * line order. udpcast synchronizes by file order alone, so this must
     * skip exactly the lines the FOS client skips (swap LVs and volumes
     * with no image file); any divergence misassigns every later stream.
     * Returns false for a sidecar this server cannot parse (a newer
     * LVMFORMAT) — the client refuses those before opening a receiver.
     *
     * @param string $sidecar full path to the dNpM.lvm sidecar
     *
     * @return array|false
     */
    private function _getLVMImageList($sidecar)
    {
        $lines = @file(
            $sidecar,
            FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
        );
        if (!$lines) {
            return false;
        }
        switch (trim(array_shift($lines))) {
            case 'LVMFORMAT 1':
                $fstypefield = 4;
                $imagefield = 5;
                break;
            case 'LVMFORMAT 2':
                $fstypefield = 5;
                $imagefield = 6;
                break;
            default:
                return false;
        }
        $lvimages = [];
        foreach ($lines as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if ($fields[0] !== 'LV') {
                continue;
            }
            if (isset($fields[$fstypefield])
                && $fields[$fstypefield] == 'swap'
            ) {
                continue;
            }
            $image = (
                isset($fields[$imagefield]) ?
                $fields[$imagefield] :
                ''
            );
            if ($image == '' || $image == '-') {
                continue;
            }
            $lvimages[] = $image;
        }
        return $lvimages;
    }
    /**
     * Logs a line once, not on every session.
     *
     * @param string $line The line.
     *
     * @return void
     */
    private static function _noteOnce($line)
    {
        static $noted = [];
        if (isset($noted[$line])) {
            return;
        }
        $noted[$line] = true;
        self::outall(' | ' . $line);
    }
    /**
     * Logs a message about one session, once.
     *
     * @param string $format  The whole translated phrase. %1$d is the session
     *                        ID and %2$s its name.
     * @param object $session The session row.
     * @param string $detail  The %3$s of the phrase, when it has one.
     *
     * @return void
     */
    private static function _noteSession(string $format, $session, string $detail = ''): void
    {
        self::_noteOnce(sprintf($format, (int)$session->id, $session->name, $detail));
    }
    /**
     * Drops a multicast address of the other IP family than the session.
     *
     * udp-sender cannot send an IPv6 session to an IPv4 group or the other
     * way round, so the value is dropped and udp-sender uses its default.
     * A value that is not an IP at all is returned unchanged: the checks
     * further down judge it.
     *
     * @param string $value       The setting value.
     * @param bool   $sessionIsV6 Whether the session is IPv6.
     *
     * @return string
     */
    private static function _dropOtherFamily($value, $sessionIsV6)
    {
        if (!$value || !filter_var($value, FILTER_VALIDATE_IP)) {
            return $value;
        }
        if (self::isIPv6($value) === $sessionIsV6) {
            return $value;
        }
        self::_noteOnce(
            ($sessionIsV6
            ? _('Ignoring IPv4 multicast address on an IPv6 session')
            : _('Ignoring IPv6 multicast address on an IPv4 session'))
            . ': ' . $value
        );
        return '';
    }
    /**
     * Sets/Gets the command needed to start the tasking
     *
     * @return string
     */
    public function getCMD()
    {
        unset(
            $filelist,
            $buildcmd,
            $cmd
        );
        $keys = [
            'FOG_MULTICAST_ADDRESS',
            'FOG_MULTICAST_DUPLEX',
            'FOG_MULTICAST_RENDEZVOUS'
        ];
        list(
            $address,
            $duplex,
            $multicastrdv
        ) = self::getSetting($keys);
        // The session's family is the family of the address udp-sender sends
        // from (getInterface() is the node's IPv6 literal for an IPv6 node).
        // The multicast group and the rendezvous address must match it, and
        // there is one setting for each, so a value of the other family is
        // dropped: udp-sender then uses its own default for that family.
        // Said once per value, not on every session.
        $sessionIsV6 = self::isIPv6($this->getInterface());
        $address = self::_dropOtherFamily($address, $sessionIsV6);
        $multicastrdv = self::_dropOtherFamily($multicastrdv, $sessionIsV6);
        // A session pinned to a site node sends on that node's network: the
        // rendezvous address belongs to the group master's (#2892).
        if ($this->_MultiSess && $this->_MultiSess->skipsRendezvous()) {
            $multicastrdv = '';
        }
        if ($address) {
            // Each concurrent session needs its own data address. With a
            // port pool configured the port's position in that pool gives
            // one directly, which is what guarantees two sessions cannot
            // land on the same address. Without a pool this falls back to
            // deriving an offset from the portbase, wrapped by the session
            // cap -- the historical behavior, and the reason
            // FOG_MULTICAST_MAX_SESSIONS ended up doubling as a modulus.
            $pool = MulticastSession::portPool();
            $index = array_search((int)$this->getPortBase(), $pool, true);
            if (false !== $index) {
                $offset = $index + 1;
            } else {
                $offset = (
                    $this->getPortBase() / 2 + 1
                ) % max(1, (int)self::getSetting('FOG_MULTICAST_MAX_SESSIONS'));
            }
            if ($sessionIsV6) {
                // The same pool arithmetic as IPv4, on the low 32 bits of
                // the address. The add wraps there and never carries into
                // the prefix. A value inet_pton rejects is dropped: it would
                // reach the root shell below as typed.
                $packed = @inet_pton($address);
                if (false !== $packed && 16 === strlen($packed)) {
                    $low = unpack('N', substr($packed, 12, 4))[1];
                    $low = ($low + $offset) & 0xFFFFFFFF;
                    $address = inet_ntop(
                        substr($packed, 0, 12) . pack('N', $low)
                    );
                } else {
                    self::_noteOnce(
                        _('Ignoring invalid multicast address') . ': ' . $address
                    );
                    $address = '';
                }
            } else {
                $address = long2ip(ip2long($address) + $offset);
            }
        }
        $maxwait = $this->getMaxwait();
        /*
         * Everything below is interpolated into a single string that
         * startTask() hands to proc_open(), which runs it through
         * /bin/sh as root -- so ';', '$()' and backticks in any token
         * are live commands. Several of these tokens are attacker
         * reachable: the node bitrate and hello interval, the duplex
         * and rendezvous settings, the image path and the on-disk
         * filenames below. Write-side validation cannot be the fix,
         * because Route::edit() copies a JSON body straight into a
         * model's databaseFields with no validation at all, and
         * because filenames and .lvm sidecar contents are never
         * "written" through FOG in the first place. So each value is
         * validated and/or escaped here at the sink, which also covers
         * sessions already queued with a historical msLogPath.
         * Reported by Aisle Research (065 / 3.27.1).
         */
        $bitrate = trim((string)$this->getBitrate());
        if ('' !== $bitrate
            && !preg_match('/^[0-9]+[kmg]?$/i', $bitrate)
        ) {
            // Not (int) cast: '100m' is a legitimate value and casting
            // would silently turn it into 100 bits/s.
            self::outall(
                sprintf(
                    ' | %s: %s',
                    _('Ignoring invalid multicast bitrate'),
                    $bitrate
                )
            );
            $bitrate = '';
        }
        $helloInterval = trim((string)$this->getHelloInterval());
        if ('' !== $helloInterval
            && !preg_match('/^[0-9]+$/', $helloInterval)
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    _('Ignoring invalid multicast hello interval'),
                    $helloInterval
                )
            );
            $helloInterval = '';
        }
        if ($multicastrdv
            && !filter_var($multicastrdv, FILTER_VALIDATE_IP)
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    _('Ignoring invalid multicast rendezvous address'),
                    $multicastrdv
                )
            );
            $multicastrdv = '';
        }
        if ($duplex
            && !in_array($duplex, ['--half-duplex', '--full-duplex'], true)
        ) {
            // Allowlist, not a sanitizer: the valid values start with
            // dashes, so anything that rejects or escapes leading
            // dashes would break multicast outright. These two are
            // exactly what the configuration page's select offers.
            // Dropping an unrecognized value leaves udp-sender on its
            // own default, matching the existing "empty -> no flag".
            self::outall(
                sprintf(
                    ' | %s: %s',
                    _('Ignoring invalid multicast duplex setting'),
                    $duplex
                )
            );
            $duplex = '';
        }
        $buildcmd = [
            UDPSENDERPATH,
            (
                $bitrate ?
                sprintf(' --max-bitrate %s', escapeshellarg($bitrate)) :
                null
            ),
            (
                $helloInterval ?
                sprintf(
                    ' --rexmit-hello-interval %s',
                    escapeshellarg($helloInterval)
                ) :
                null
            ),
            (
                $this->getInterface() ?
                // Normally derived locally from `ip route`, but #908 added
                // the node's stored Interface field as a fallback, so this
                // can now genuinely come from the database. The escaping
                // was already here for exactly that eventuality.
                sprintf(' --interface %s', escapeshellarg($this->getInterface())) :
                null
            ),
            sprintf(
                ' --min-receivers %d',
                $this->getClientCount()
            ),
            // {MAXWAIT} rather than '%d': the whole command used to be
            // run back through sprintf() below, and escapeshellarg()
            // does not neutralize '%'. Once the values are escaped, a
            // '%' anywhere in them (a bitrate of '100%', a filename
            // containing '%s') would turn an injection into a PHP 8
            // ArgumentCountError and kill the daemon instead. Dropping
            // the format string removes that class entirely.
            ' --max-wait {MAXWAIT}',
            (
                $address ?
                sprintf(' --mcast-data-address %s', $address) :
                null
            ),
            (
                $multicastrdv ?
                sprintf(' --mcast-rdv-address %s', $multicastrdv) :
                null
            ),
            sprintf(' --portbase %d', $this->getPortBase()),
            sprintf(' %s', $duplex),
            ' --ttl 32',
            ' --nokbd',
            ' --nopointopoint',
        ];
        $buildcmd = array_values(array_filter($buildcmd));
        // Initialized up front because the LVM scan below reads it before
        // adding its placeholder. An image directory where nothing matched
        // -- every partition split, or a stray directory -- reached that
        // array_diff() with $filelist never assigned, which is an
        // undefined-variable warning now and a TypeError later.
        $filelist = [];
        $lvfiles = [];
        $lvmscan = false;
        // Every entry collected below is a bare filename that the send
        // loop joins onto this directory. It is the image path itself
        // in all but the single-file case, which reassigns it.
        $imagedir = rtrim($this->getImagePath(), DS);
        // Read once: the collection below and the send loop both need it.
        $split = in_array($this->getImageFormat(), [2, 4, 6], true);
        switch ($this->getImageType()) {
            case 1:
                switch ($this->getOSID()) {
                    case 1:
                    case 2:
                        if (is_file($this->getImagePath())) {
                            // Here the image path names the image file
                            // itself, not a directory holding one. The
                            // send loop still assembles
                            // "<directory>/<filename>", so it gets the
                            // containing directory and the basename;
                            // pushing the whole path made every --file
                            // argument "<imagepath>/<imagepath>", which
                            // cannot exist -- is_file() just proved the
                            // first half is a file, so it holds
                            // nothing. Multicast of a single-file image
                            // has never worked on this branch.
                            $imagedir = rtrim(
                                dirname($this->getImagePath()),
                                DS
                            );
                            $filelist[] = basename($this->getImagePath());
                            break;
                        }
                        // no break
                    case 5:
                    case 6:
                    case 7:
                        $files = scandir($this->getImagePath());
                        $sys = preg_grep('#(sys\.img\..*$)#i', $files);
                        $rec = preg_grep('#(rec\.img\..*$)#i', $files);
                        if (count($sys) || count($rec)) {
                            if (count($sys)) {
                                $filelist[] = 'sys.img.*';
                            }
                            if (count($rec)) {
                                $filelist[] = 'rec.img.*';
                            }
                        } else {
                            $lvmscan = true;
                            $filename = 'd1p%d.%s';
                            $iterator = new \DirectoryIterator(
                                $this->getImagePath()
                            );
                            foreach ($iterator as $fileInfo) {
                                if ($fileInfo->isDot()) {
                                    continue;
                                }
                                sscanf(
                                    $fileInfo->getFilename(),
                                    $filename,
                                    $part,
                                    $ext
                                );
                                $this->_addPartFile(
                                    $filelist,
                                    $fileInfo->getFilename(),
                                    $ext,
                                    $split
                                );
                                unset($part, $ext);
                            }
                            unset($iterator);
                        }
                        unset($files, $sys, $rec);
                        break;
                    default:
                        $lvmscan = true;
                        $filename = 'd1p%d.%s';
                        $iterator = new \DirectoryIterator(
                            $this->getImagePath()
                        );
                        foreach ($iterator as $fileInfo) {
                            if ($fileInfo->isDot()) {
                                continue;
                            }
                            sscanf(
                                $fileInfo->getFilename(),
                                $filename,
                                $part,
                                $ext
                            );
                            $this->_addPartFile(
                                $filelist,
                                $fileInfo->getFilename(),
                                $ext,
                                $split
                            );
                            unset($part, $ext);
                        }
                        unset($iterator);
                }
                break;
            case 2:
                $lvmscan = true;
                $filename = 'd1p%d.%s';
                $iterator = new \DirectoryIterator(
                    $this->getImagePath()
                );
                foreach ($iterator as $fileInfo) {
                    if ($fileInfo->isDot()) {
                        continue;
                    }
                    sscanf(
                        $fileInfo->getFilename(),
                        $filename,
                        $part,
                        $ext
                    );
                    $this->_addPartFile(
                        $filelist,
                        $fileInfo->getFilename(),
                        $ext,
                        $split
                    );
                    unset($part, $ext);
                }
                unset($iterator);
                break;
            case 3:
                $lvmscan = true;
                $filename = 'd%dp%d.%s';
                $iterator = new \DirectoryIterator(
                    $this->getImagePath()
                );
                foreach ($iterator as $fileInfo) {
                    if ($fileInfo->isDot()) {
                        continue;
                    }
                    sscanf(
                        $fileInfo->getFilename(),
                        $filename,
                        $device,
                        $part,
                        $ext
                    );
                    $this->_addPartFile(
                        $filelist,
                        $fileInfo->getFilename(),
                        $ext,
                        $split
                    );
                    unset($device, $part, $ext);
                }
                unset($iterator);
                break;
            case 4:
                $iterator = new \DirectoryIterator(
                    $this->getImagePath()
                );
                foreach ($iterator as $fileInfo) {
                    if ($fileInfo->isDot()) {
                        continue;
                    }
                    $filelist[] = $fileInfo->getFilename();
                }
                unset($iterator);
        }
        if ($lvmscan) {
            /*
             * Per-LV LVM images (dNpM.lvm sidecars) have no dNpM.img for
             * that partition; a placeholder of that name keeps the sort
             * and single-partition filter behaving as if it existed, and
             * the send loop below expands it into the sidecar's LV image
             * files in line order — the order the FOS client restores in.
             */
            $iterator = new \DirectoryIterator(
                $this->getImagePath()
            );
            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isDot()) {
                    continue;
                }
                if (!preg_match(
                    '/^(d\d+p\d+)\.lvm$/',
                    $fileInfo->getFilename(),
                    $match
                )
                ) {
                    continue;
                }
                if ($this->getImageType() != 3
                    && strpos($match[1], 'd1p') !== 0
                ) {
                    continue;
                }
                $lvimages = $this->_getLVMImageList(
                    $this->getImagePath() . DS . $fileInfo->getFilename()
                );
                if ($lvimages === false) {
                    continue;
                }
                $placeholder = $match[1] . '.img';
                $filelist = array_diff((array)$filelist, [$placeholder]);
                $filelist[] = $placeholder;
                $lvfiles[$placeholder] = $lvimages;
            }
            unset($iterator);
        }
        @natcasesort($filelist);
        // $this->, not self::: getPartitions() is an instance accessor like
        // every other one on this class, and self:: binds statically to
        // MulticastTask, so any subclass override is silently ignored. No
        // subclass ships today, but it makes the method untestable in
        // isolation -- an override is skipped and the real one queries
        // whatever session is loaded. Behavior in the daemon is unchanged.
        $partid = $this->getPartitions();
        if ($partid < 1) {
            $filelist = array_values((array)$filelist);
        } else {
            $filelist = array_values(
                preg_grep("/^d[0-9]p$partid\.img$/", (array)$filelist)
            );
        }
        $sendfiles = [];
        foreach ($filelist as $file) {
            if (!isset($lvfiles[$file])) {
                $sendfiles[] = $file;
                continue;
            }
            foreach ($lvfiles[$file] as $lvfile) {
                $sendfiles[] = $lvfile;
            }
        }
        /*
         * One entry per udp-sender invocation, each holding the list of
         * files whose concatenation is that invocation's stream.
         *
         * FOS opens one udp-receiver per *partition*, not per file
         * (funcs.sh writeImage() with mc=yes), and on the unicast path
         * feeds that partition with "cat <path>/<name>*". So a partition
         * split across several chunks has to arrive as a single stream;
         * sending a sender per chunk misassigns every later partition.
         * 'sys.img.*' is one such partition, while 'rec.img.NNN' is one
         * partition each -- the asymmetry is FOS's, mirrored here rather
         * than guessed at. Refs #897.
         *
         * 'sys.img.*' and 'rec.img.*' are pushed as literal wildcards
         * above and were expanded by /bin/sh, which the escaping below
         * would turn into a single literal filename that does not
         * exist. Expand them here instead. glob()'s default sort is
         * the same collating order the shell used, so the on-the-wire
         * order -- the only thing keeping the receivers in sync -- does
         * not change. Part of the 065 sink fix.
         */
        $streams = [];
        $streamIds = [];
        $claimed = [];
        foreach ($sendfiles as $file) {
            if (isset($claimed[$file])) {
                continue;
            }
            if (false !== strpos($file, '*')) {
                $matches = glob($imagedir . DS . $file);
                if (empty($matches)) {
                    self::outall(
                        sprintf(
                            ' | %s: %s',
                            _('No files matched multicast image pattern'),
                            $file
                        )
                    );
                    continue;
                }
                $matches = array_map('basename', $matches);
                if ('sys.img.*' === $file) {
                    // One partition spread over sys.img.000, .001 ...
                    // The client names it with the same glob, so the id
                    // is the stem both sides collapse to.
                    $streams[] = $matches;
                    $streamIds[] = self::_streamStem($matches[0]);
                    continue;
                }
                foreach ($matches as $match) {
                    // rec.img.000 / rec.img.001 are whole partitions, not
                    // chunks: the client asks for each by its exact name.
                    $streams[] = [$match];
                    $streamIds[] = $match;
                }
                continue;
            }
            /*
             * A raw image (type 4) is one partition, stored as <img>.000
             * in every format. FOS restores it with the <img>* glob.
             * FOS names that stream by the stem <img>. So a raw image
             * always takes the chunk path below, globbed from its stem.
             */
            $raw = 4 == $this->getImageType();
            if (!$split && !$raw) {
                $streams[] = [$file];
                $streamIds[] = $file;
                continue;
            }
            /*
             * Split formats store a partition (or an LV named by a .lvm
             * sidecar) as <name>.000, <name>.001 ... and never as a bare
             * <name>. FOS restores it with exactly this glob and cats the
             * result into one receiver, so send it as one stream. $claimed
             * keeps a chunk that also reached the list on its own from
             * being sent a second time. Refs #898.
             */
            $chunks = glob(
                $imagedir . DS . ($raw ? self::_streamStem($file) : $file) . '*'
            );
            if (empty($chunks)) {
                self::outall(
                    sprintf(
                        ' | %s: %s',
                        _('No files matched multicast image pattern'),
                        $file
                    )
                );
                continue;
            }
            $chunks = array_map('basename', $chunks);
            foreach ($chunks as $chunk) {
                $claimed[$chunk] = true;
            }
            $streams[] = $chunks;
            // Split layouts are always chunk-suffixed and the client
            // always globs them, single chunk included.
            $streamIds[] = self::_streamStem($chunks[0]);
        }
        ob_start();
        foreach ($streams as $i => $stream) {
            $cmd = str_replace(
                '{MAXWAIT}',
                (string)(
                    $i == 0 ?
                    $maxwait :
                    600
                ),
                implode($buildcmd)
            );
            $paths = [];
            foreach ($stream as $file) {
                $paths[] = escapeshellarg($imagedir . DS . $file);
            }
            /*
             * Every stream is prefixed with a fixed 128-byte identity
             * header naming the image file it carries, and therefore
             * goes in on stdin -- including the single-file case, which
             * used to pass --file. udp-sender accepts a single --file
             * and discards the rest ("Extra argument ... ignored"),
             * which is separately why a multi-chunk partition used to go
             * out truncated; with no --file it reads stdin, so chunks
             * are concatenated onto it in the same order cat would use
             * unicast.
             */
            printf(
                '{ printf %s %s; cat %s; } | %s;',
                escapeshellarg(self::STREAM_HEADER_FORMAT),
                escapeshellarg($streamIds[$i]),
                implode(' ', $paths),
                $cmd
            );
        }
        unset($filelist, $sendfiles, $streams, $lvfiles, $buildcmd);
        return ob_get_clean();
    }
    /**
     * Starts our tasking as needed
     *
     * @return bool
     */
    public function startTask()
    {
        $this->_MultiSess = new MulticastSession($this->getID());
        if (null !== $this->_MultiSess->archiveGeneration()) {
            try {
                $archive = $this->_MultiSess->archivedSource($this->_intNodeID, 0, true);
                $this->_strImage = self::_archiveDirectory($archive);
            } catch (DeployRefused $error) {
                // The manager only says that the session failed to start.
                self::outall(
                    ' | ' . sprintf(
                        _('Session %1$d (%2$s) cannot start: %3$s'),
                        $this->getID(),
                        $this->getName(),
                        self::stripQueryDebug(($error->getPrevious() ?? $error)->getMessage())
                    )
                );
                return false;
            }
            $this->_applyArchive($archive['settings']);
        } elseif ('' !== ImagingEngine::refusal($this->_MultiSess->getImage(), true)) {
            return false;
        }
        if (file_exists($this->getUDPCastLogFile())) {
            unlink($this->getUDPCastLogFile());
        }
        $this->startTasking($this->getCMD(), $this->getUDPCastLogFile());
        $this->procRef = array_shift($this->procRef);
        // One status call: PHP before 8.3 gives the exit code to the first
        // one only, and a sender that ended at once lost it here (#3470).
        $status = $this->getProcStatus($this->procRef);
        $running = false !== $status && $status['running'];
        $this->_startExit = $running
            ? null
            : (false === $status ? self::NOT_STARTED : (int)$status['exitcode']);
        // Persist who owns this sender. procRef alone is in-process memory,
        // so without this a daemon restart cannot tell an orphaned sender
        // from a session that never started.
        // A new sender has transmitted nothing yet, so the session is
        // joinable again until recordTransferStart() says otherwise.
        $this->_transferRecorded = false;
        $fields = [
            'stateID' => self::getQueuedState(),
            'senderpid' => $running ? (int)$this->getPID($this->procRef) : 0,
            // A failed spawn keeps the claim: the next pass of the manager
            // ends the session, and a storage node may end only a session
            // it holds (#3462). The manager releases it after that.
            'sendernode' => $this->_intNodeID,
            'transferstart' => null,
        ];
        if ($running) {
            $fields['senderstart'] = self::niceDate()->format('Y-m-d H:i:s');
        }
        // A storage node asks the main server to write (#2988, ADR 0062).
        MulticastSessionWrites::state($this->_MultiSess, $fields);
        return $running;
    }
    /**
     * Resolve the verified tree on the sending node.
     *
     * @param array $archive What MulticastSession::archivedSource() returned.
     *
     * @return string
     */
    private static function _archiveDirectory(array $archive): string
    {
        $path = rtrim($archive['root'], '/') . '/' . $archive['path'];
        $root = realpath($archive['root']);
        $resolved = realpath($path);
        if (false === $root || false === $resolved || !is_dir($resolved)
            || $resolved !== rtrim($root, '/') . '/' . $archive['path']
        ) {
            throw new DeployRefused(_('The archived multicast image tree is unavailable'));
        }
        return $resolved;
    }
    /**
     * The exit code of a sender that no longer runs.
     *
     * A sender that was not running right after its start keeps what that
     * first look found (#3470).
     *
     * @param array|bool $status What getProcStatus() returned.
     *
     * @return int The code, NOT_STARTED when no process was ever made, or
     *             -1 when it could not be determined.
     */
    public function senderExitCode($status)
    {
        if (null !== $this->_startExit) {
            return $this->_startExit;
        }
        return false !== $status ? (int)$status['exitcode'] : -1;
    }
    /**
     * Kills the tasking as needed
     *
     * @param bool $release Release the sender reference too. False when the
     *                      caller ends the session next: a storage node may
     *                      end only a session it still holds (#3462).
     *
     * @return bool
     */
    public function killTask($release = true)
    {
        $gone = $this->killTasking();
        if (file_exists($this->getUDPCastLogFile())) {
            unlink($this->getUDPCastLogFile());
        }
        // clearSenderRef() self-guards on liveness, so there is no check of
        // $gone here: on a successful kill it releases the row, and on a
        // sender that survived it deliberately does nothing, leaving the
        // reference for _reconcileOrphanedSenders() to find.
        if ($release) {
            $this->clearSenderRef();
        }
        return $gone;
    }
    /**
     * Clears the persisted sender ownership for this session.
     *
     * Called once the sender is gone (killed, completed or canceled) so
     * startup reconciliation does not later mistake a stale row for a live
     * orphan. senderstart is deliberately left alone: nothing reads it while
     * senderpid is 0, and keeping it records when the sender last ran.
     *
     * This writes the two columns directly rather than saving _MultiSess.
     * That object was loaded when the task was constructed and is stale by
     * the time a sender is killed -- FOGController::save() writes every
     * field it holds, so saving it here would put the pre-cancel state,
     * name and client count back and hand the session straight back to the
     * daemon to start again.
     *
     * @return bool True when the reference was released.
     */
    public function clearSenderRef()
    {
        // Refuse while the sender is still alive. Zeroing senderpid is
        // precisely what makes a session invisible to
        // _reconcileOrphanedSenders(), so doing it to a sender that
        // survived killTask() strands a udp-sender holding its portbase
        // with nothing left that would ever clean it up. The pid tested is
        // the pre-kill one still held on the in-memory session object,
        // which is the whole reason the manager clears AFTER cancel() and
        // complete() rather than inside them.
        $pid = (int)$this->_MultiSess->get('senderpid');
        if ($pid > 0
            && $this->isPidAlive($pid, basename(UDPSENDERPATH))
        ) {
            return false;
        }
        MulticastSessionWrites::release((int)$this->getID());
        return true;
    }
    /**
     * Updates the stats of the tasking
     *
     * @return void
     */
    public function updateStats()
    {
        $MSAssocs = Route::getIds(
            'multicastsessionassociation',
            ['msID' => $this->_intID],
            'taskID'
        );
        $TaskPercent = [];
        foreach ($MSAssocs as $TaskID) {
            $TaskPercent[] = (new Task($TaskID))->get('percent');
        }
        $TaskPercent = array_unique($TaskPercent);
        // Write the one column this owns. updateStats() runs against the
        // task held in $KnownTasks, whose _MultiSess was loaded when the
        // session was first seen, and FOGController::save() writes every
        // field it holds -- so saving the whole object here put that
        // first-seen snapshot back every tick. That silently undid the
        // clients counter TaskQueue::checkIn() increments as hosts arrive,
        // which is why a session's client count never climbed.
        MulticastSessionWrites::stats((int)$this->_intID, self::maxId($TaskPercent));
    }
    /**
     * Reads where the current udp-sender is from its log.
     *
     * The session's senders run one after another, one per partition
     * stream, and every one appends to the same log. Each starts by
     * printing "Udp-sender <version>", so only the text after the last
     * banner describes the sender running now. The patterns are the
     * printf formats in udpcast's participants.c and udps-negotiate.c.
     *
     * @param string $log The udp-sender log text.
     *
     * @return array ['started' => bool, 'connected' => int]
     */
    public static function senderLogState($log)
    {
        $log = (string)$log;
        $at = strrpos($log, 'Udp-sender ');
        if (false === $at) {
            return ['started' => false, 'connected' => 0];
        }
        $current = substr($log, $at);
        // Distinct addresses: a receiver that retries its connect request
        // is announced again and is still one host.
        preg_match_all(
            '/^New connection from (\S+)/m',
            $current,
            $joined
        );
        preg_match_all(
            '/^Disconnecting #\d+ \((\S+)\)/m',
            $current,
            $left
        );
        $connected = array_diff(
            array_unique($joined[1]),
            array_unique($left[1])
        );
        return [
            'started' => false !== strpos($current, 'Starting transfer'),
            'connected' => count($connected)
        ];
    }
    /**
     * Records on the session that udp-sender has begun transmitting.
     *
     * MulticastSession::isJoinable() closes the PXE join on this column.
     * The sender's log is the only place that knows, and it sits on the
     * storage node running the sender, which need not be the server that
     * answers the boot menu. So the manager reads the log and writes the
     * moment into the database. Written once per sender: the first
     * "Starting transfer" means data is on the wire, and a machine joining
     * after it would receive a partial image. Issue #1922.
     *
     * The column is written directly, not through save(): _MultiSess is
     * the copy from first sighting, and save() writes every field it holds.
     *
     * @return bool True when this call recorded the start.
     */
    public function recordTransferStart()
    {
        if ($this->_transferRecorded) {
            return false;
        }
        $logfile = $this->getUDPCastLogFile();
        if (!is_readable($logfile)) {
            return false;
        }
        // The whole log, which is of this sender only: a small first stream can
        // start and end between two passes, and the next one then waits.
        if (false === strpos((string)file_get_contents($logfile), 'Starting transfer')) {
            return false;
        }
        // Written by id, not saved from the first-sighting copy.
        MulticastSessionWrites::transferStart((int)$this->getID(), self::niceDate()->format('Y-m-d H:i:s'));
        $this->_transferRecorded = true;
        return true;
    }
    /**
     * Tells a waiting udp-sender to start now.
     *
     * udp-sender was launched with --min-receivers set to the hosts the
     * session had then, and that number cannot change while it runs. When
     * hosts are canceled out of the session, the sender would still wait
     * the full --max-wait for them, and each later partition stream would
     * wait for them again. udpcast lets any receiver end the wait with
     * CMD_GO (udps-negotiate.c), and it accepts the message from any
     * address whose source port is the session's portbase. So once every
     * host still in the session has connected, this sends that message.
     *
     * It sends only when hosts were removed (fewer expected than the
     * sender was launched for), every remaining task has checked in, and
     * the current sender has not started and reports at least that many
     * connections.
     *
     * A site child (parentID set, #2892) is the other case. Its sender was
     * launched for the whole family, so "fewer expected than launched" is
     * always true and tells nothing. The child sends when each of its own
     * live hosts has arrived and connected, and every task still on the
     * parent has booted or the parent's window has closed.
     *
     * @param int    $expected Hosts the session still waits for.
     * @param array  $liveIDs  Task ids still in the session.
     * @param string $senderIP Address udp-sender listens on.
     *
     * @return bool True when the start message was sent.
     */
    public function startIfAllConnected($expected, $liveIDs, $senderIP)
    {
        $expected = (int)$expected;
        $parentID = (int)$this->getSess()->get('parentID');
        if ($parentID > 0) {
            // A site child (#2892): its sender was launched for the whole
            // family and can never see that many, so it is told to go when
            // its own live hosts have all connected and no host still on the
            // parent can move in. The family count passed in is not used.
            $expected = count($liveIDs);
            if ($expected < 1
                || !$senderIP
                || !MulticastSession::parentLetsChildStart($parentID)
            ) {
                return false;
            }
        } elseif ($expected < 1
            || $expected >= (int)$this->getClientCount()
            || count($liveIDs) < $expected
            || !$senderIP
        ) {
            return false;
        }
        // A multicast task is checked in when its host arrives, and
        // TaskQueue::checkIn() then moves it to in progress. Either state
        // means "this host has arrived". Counting checked-in alone never
        // matched a live session, so the start message was never sent.
        $arrivedIDs = MulticastSession::arrivedTaskIDs((array)$liveIDs);
        // A hostless token task (forum 18086) from an old FOS never checks
        // in. While it is still Queued it does not hold the registered hosts
        // back, as the unregistered joiner (no task) never did. A registered
        // task that has not arrived still blocks.
        foreach (array_diff($liveIDs, $arrivedIDs) as $pendingID) {
            $pending = new Task($pendingID);
            if ($pending->isHostless()
                && (int)$pending->get('stateID') === (int)self::getQueuedState()
            ) {
                continue;
            }
            return false;
        }
        $logfile = $this->getUDPCastLogFile();
        if (!is_readable($logfile)) {
            return false;
        }
        $state = self::senderLogState(file_get_contents($logfile));
        if ($state['started'] || $state['connected'] < $expected) {
            return false;
        }
        $port = (int)$this->getPortBase();
        // An IPv6 sender needs the address bracketed in the URL and an IPv6
        // wildcard to bind: an IPv4 source cannot reach it. IPv4 is
        // unchanged.
        $senderIsV6 = self::isIPv6(self::canonicalIP($senderIP));
        $sock = @stream_socket_client(
            sprintf('udp://%s:%d', self::urlHost($senderIP), $port + 1),
            $errno,
            $errstr,
            1,
            STREAM_CLIENT_CONNECT,
            stream_context_create(
                [
                    'socket' => [
                        'bindto' => sprintf(
                            $senderIsV6 ? '[::]:%d' : '0.0.0.0:%d',
                            $port
                        )
                    ]
                ]
            )
        );
        if (!$sock) {
            self::outall(
                sprintf(
                    ' | %s %s: %s',
                    _('Could not signal udp-sender for session'),
                    $this->getName(),
                    $errstr
                )
            );
            return false;
        }
        // struct go in udpc-protoc.h: uint16 opCode, int16 reserved, both
        // in network order. CMD_GO is 2 in the opCode enum.
        $sent = fwrite($sock, pack('nn', 2, 0));
        fclose($sock);
        return 4 === $sent;
    }
    /**
     * Updates task ID list in case of MC session joins via PXE menu
     *
     * @param array $newTaskIDs The array of task ids to set.
     *
     * @return void
     */
    public function setTaskIDs($newTaskIDs = [])
    {
        $this->_taskIDs = $newTaskIDs;
    }
}
