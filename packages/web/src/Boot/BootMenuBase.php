<?php
/**
 * Transport-agnostic half of the FOG boot menu
 *
 * PHP version 7.4+
 *
 * @category BootMenuBase
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\MulticastSessionAssociation;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\TaskType;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentToken;
use FOG\Net\NetworkScopes;
use FOG\Net\TaskBootArm;
use FOG\Router\Route;
use FOG\Service\NodeWrites;
use FOG\Util\ArchiveUnicast;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareApproval;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;

/**
 * Transport-agnostic half of the FOG boot menu
 *
 * getTasking() decides what a tasked host should boot and with which kernel
 * arguments. None of that reasoning is iPXE's -- it is FOG's -- but it lived
 * inside IpxeBootMenu because iPXE was the only consumer. A second bootloader
 * (U-Boot/extlinux, for ARM boards whose firmware cannot chain iPXE) needs the
 * identical decisions and a completely different output syntax, so the
 * decisions live here and each subclass renders them.
 *
 * Subclasses supply the four rendering hooks below and nothing else about
 * tasking: if a change belongs in one renderer only, it belongs in a hook.
 *
 * @category BootMenuBase
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class BootMenuBase extends FOGBase
{
    /**
     * Every key=value variable taskKernelArgs() can emit.
     *
     * service/hostinfo.php drops these from its own fields before it merges
     * the task variables, so a plugin cannot send one that the kernel line
     * leaves out. The flags irqpoll and debug have no value and are not here.
     * Keep it in step with the array taskKernelArgs() returns.
     *
     * @var array
     */
    const TASK_KEYS = [
        'mac', 'ftp', 'storage', 'fosscripts', 'storageip', 'osid', 'osfamily', 'mcastrdv',
        'hostname', 'chkdsk', 'img', 'imgType', 'imgPartitionType', 'imgid',
        'imgFormat', 'PIGZ_COMP', 'shutdown', 'fdrive', 'hostearly', 'pct',
        'ignorepg', 'port', 'mcastMaxWait', 'winuser', 'isdebug', 'seconds',
        'bitlockerbypass', 'taskinfo', 'shutdownforced', 'diskcheck',
        'diskselect', 'fwfirst', 'fwafter', 'captureautorepair', 'wimcompress',
        'cleanbootentries', 'cleanorphanedbootentries', 'confirmreboot',
        'wimindex', 'wimappliedbytes', 'wimrecovery', 'wimfaststartupoff',
        'faststartupoff', 'fogcaptureauto', 'raid', 'mdraid',
    ];
    /**
     * True while a file is rendered for TFTP, with no client behind it (#2991).
     *
     * Set by UbootBootMenu::buildForHost() for UbootTftpSync. Only a live
     * boot request from the client chooses or changes the task's node: a
     * render-only pass reads the recorded node, writes nothing to the task
     * and arms nothing.
     *
     * @var bool
     */
    protected static $renderOnly = false;
    /**
     * The kernel string
     *
     * @var string
     */
    protected $_kernel;
    /**
     * The storage prefix stripped back out of the kernel string
     *
     * @var string
     */
    protected $_storage;

    /**
     * Render the menu a host with no tasking should see.
     *
     * @return void
     */
    abstract public function printDefault();

    /**
     * Render the "this MAC is image-ignored" refusal.
     *
     * @return void
     */
    abstract protected function _printImageIgnored();

    /**
     * Render the refusal of a deploy by the image deploy policy (#2429).
     *
     * getTasking() returns right after it: a refused host is handed no
     * kernel line, so FOS never mounts a node without a verified copy.
     *
     * @param string $reason why the policy refused, for the person at the
     *                       machine
     *
     * @return void
     */
    abstract protected function _printDeployRefused($reason);

    /**
     * Show waiting for preparation. Boot formats that can rechain may retry.
     */
    protected function _printArchivePreparing($reason)
    {
        $this->_printDeployRefused($reason);
    }

    /**
     * Render a kernel chain for a task.
     *
     * @param array $kernelArgsArray the argument set getTasking() computed
     *
     * @return void
     */
    abstract protected function _printTasking($kernelArgsArray);

    /**
     * Render a memtest tasking (task type 4).
     *
     * Memtest is not a kernel-and-init chain -- it is a memdisk image -- so
     * the argument set getTasking() computed does not apply to it and the
     * hook takes no arguments.
     *
     * @return void
     */
    abstract protected function _printMemtestTasking();

    /**
     * The MAC by which FOS names this host to the server for a whole task.
     *
     * The primary MAC, or else the first additional one. Only a MAC that
     * service/hostinfo.php and the check-in accept: approved, not ignored for
     * imaging, and not in the pending MAC filter. The agent's poll gives this
     * MAC to a WinPE that the agent stages (Agent\State, #4563).
     *
     * @param Host $Host the host
     *
     * @return string the MAC, or '' when the host has none to use
     */
    public static function taskMac(Host $Host)
    {
        $Mac = $Host->get('mac');
        $mac = (string)$Mac;
        if ('' !== $mac
            && !$Mac->isPending()
            && !$Mac->isImageIgnored()
            && self::parseMacList($mac, true)
        ) {
            return $mac;
        }
        $macs = (array)Route::getIds(
            'macaddressassociation',
            ['hostID' => (int)$Host->get('id'), 'pending' => [0, '']],
            'mac'
        );
        sort($macs);
        $macs = $macs ? self::parseMacList($macs, true) : [];
        return $macs ? (string)$macs[0] : '';
    }

    /**
     * Why no task of this host can start: it has no taskMac() (#4550).
     *
     * @param Host $Host the host
     *
     * @return string what the person at the computer reads, '' when it can start
     */
    private static function _taskMacRefusal(Host $Host)
    {
        $failedReads = PDODB::$failedQueries;
        if ('' !== self::taskMac($Host)) {
            return '';
        }
        $find = ['hostID' => (int)$Host->get('id')];
        $ignored = Route::getIds('macaddressassociation', $find + ['pending' => [0, ''], 'imageIgnore' => 1], 'mac');
        $pending = Route::getIds('macaddressassociation', $find + ['pending' => 1], 'mac');
        // A failed read looks like a host with no MAC.
        if ($failedReads !== PDODB::$failedQueries) {
            return _('The task does not start: the FOG server could not read its database. This computer tries again at its next network boot.');
        }
        if ($pending) {
            return _('The task does not start: the MAC address of this host waits for approval. Approve it in FOG.');
        }
        if ($ignored) {
            return _('The task does not start: the MAC address of this host is ignored for imaging. Turn off Ignore Imaging for it in FOG, or add another one.');
        }
        return _('The task does not start: this host has no MAC address that FOG can use. Add one to the host in FOG.');
    }

    /**
     * The renderer for a task-specific WinPE boot, when supported.
     *
     * Its arguments are bool $verificationPending = false and array $post =
     * [], the fields that name the task to WinPE (IpxeBootMenu).
     *
     * @return callable|null
     */
    protected function _winpeTaskRenderer(): ?callable
    {
        return null;
    }

    /**
     * Why this client cannot boot WinPE for a WIM task, '' when it can.
     *
     * wimboot is x86 only. The base answer is a refusal: the U-Boot menu
     * serves ARM boards. IpxeBootMenu answers for an iPXE client.
     *
     * @return string
     */
    protected function _winpeClientRefusal(): string
    {
        return _('WIM imaging needs an x86_64 client: wimboot does not run on ARM or 32-bit UEFI.');
    }

    /**
     * The web address and bare pin this boot gives WinPE, ['', ''] when it
     * has none. The transport guard refuses ['', ''].
     *
     * @return array [string web, string pin]
     */
    protected function _winpeWeb(): array
    {
        return ['', ''];
    }

    /**
     * Why the WIM task of a host cannot boot WinPE, before any node is
     * chosen; '' when it can (#3029 U2). Only a unicast deploy or capture of
     * a registered host passes. The deploy of a computer with no host record
     * does not come here: IpxeBootMenu::falseTasking() makes and boots it
     * (#3576). The checks that need the node are
     * ImagingEngine::wimTransportRefusal(), later.
     *
     * @param object $Task     the task
     * @param object $TaskType its type
     * @param object $Image    its image
     *
     * @return string
     */
    private function _winpeTaskRefusal($Task, $TaskType, $Image): string
    {
        $reason = ImagingEngine::refusal(
            $Image,
            false,
            ImagingEngine::RUNNER_WINPE,
            (bool)$TaskType->isCapture()
        );
        if ('' !== $reason) {
            return $reason;
        }
        // The client first: an ARM board can never boot it, whatever the
        // task holds.
        $reason = $this->_winpeClientRefusal();
        if ('' !== $reason) {
            return $reason;
        }
        // The host, the task and the image. Then the MAC by which WinPE asks
        // for the task: by its network cards it could get the task of another
        // host (#4563).
        return ImagingEngine::hostTaskRefusal(
            $Task,
            $TaskType,
            $Image,
            self::$Host
        ) ?: self::_taskMacRefusal(self::$Host);
    }

    /**
     * Get's a current tasking if any
     *
     * @return void
     */
    public function getTasking()
    {
        // A temporary task's boot proof goes only to the authenticated
        // menu request that reserved it. A MAC-only boot cannot resume it.
        if (self::$Host->isMaintenanceOnly()) {
            $this->printDefault();
            return;
        }
        $Task = self::$Host->get('task');
        if (!$Task->isValid() || $Task->isSnapinTasking()) {
            $this->printDefault();
        } else {
            // No task for an ignored primary MAC: return before the node is
            // recorded and the task is armed.
            if (self::$Host->get('mac')->isImageIgnored()) {
                $this->_printImageIgnored();
                return;
            }
            // FOS asks for its task by the MAC of the host. Without one it
            // would ask by its network cards, and could get the task of
            // another host (#4550). Memtest asks the server for nothing.
            $refusal = TaskType::MEMTEST === (int)$Task->get('typeID')
                ? ''
                : self::_taskMacRefusal(self::$Host);
            if ('' !== $refusal) {
                $this->_printDeployRefused($refusal);
                return;
            }
            $TaskType = $Task->getTaskType();
            $archived = ArchiveUnicast::selected($Task);
            $imagingTasks = $TaskType->isImagingTask();
            $MulticastSession = null;
            if ($TaskType->isMulticast()) {
                $msaID = self::maxId(Route::getIds('multicastsessionassociation', ['taskID' => $Task->get('id')]));
                $MulticastSessionAssoc = new MulticastSessionAssociation($msaID);
                $MulticastSession = $MulticastSessionAssoc->getMulticastSession();
                // The host keeps its own assigned image; the session image
                // reaches the boot through reconcileMulticastImage() (#2213).
            }
            // An archived session follows the settings recorded with its
            // generation, so the image's Current engine never decides it.
            $archiveMulticast = $MulticastSession
                && null !== $MulticastSession->archiveGeneration();
            $this->_kernel = str_replace(
                $this->_storage,
                '',
                $this->_kernel
            );
            $winpe = null;
            if ($TaskType->isInitNeededTasking()) {
                $Image = $Task->getImage();
                // With no session there is no recorded engine to judge.
                // archivedSource() below judges the one an archive recorded.
                if ($TaskType->isMulticast() && !$archiveMulticast) {
                    $reason = ImagingEngine::refusal($Image, true);
                    if ('' !== $reason) {
                        $this->_printDeployRefused($reason);
                        return;
                    }
                }
                $Image = self::reconcileMulticastImage(
                    $Task,
                    $MulticastSession ?? null,
                    $Image
                );
                if ($imagingTasks || $TaskType->isMulticast()) {
                    if (!$TaskType->isMulticast()
                        && !$archived && ImagingEngine::WIM === $Image->get('engine')
                    ) {
                        // Each refusal names its reason (#3029 U2), so an
                        // admin can fix the one thing that is missing.
                        $reason = $this->_winpeTaskRefusal($Task, $TaskType, $Image);
                        $winpe = '' === $reason && !self::$renderOnly
                            ? $this->_winpeTaskRenderer()
                            : null;
                        if (null === $winpe) {
                            $this->_printDeployRefused(
                                '' !== $reason
                                    ? $reason
                                    : _('No complete WinPE media is set to "Use for WIM imaging".')
                            );
                            return;
                        }
                    } elseif (!$archived && !$archiveMulticast) {
                        // A task of an edition is a WIM task (#3571). FOS must
                        // not run it when its image has another engine now.
                        $reason = ImagingEngine::refusal(
                            $Image,
                            $TaskType->isMulticast(),
                            ImagingEngine::RUNNER_FOS,
                            (bool)$TaskType->isCapture()
                        ) ?: WimEdition::taskRefusal($Task, $Image);
                        if ('' !== $reason) {
                            $this->_printDeployRefused($reason);
                            return;
                        }
                    }
                }
                // #2991: only a live boot request from the client chooses or
                // changes the task's node, and a WinPE boot saves it only
                // once it is bound, below.
                $refusedNodeIDs = [];
                try {
                    list($StorageGroup, $StorageNode, $MulticastSession) = self::chooseTaskNode(
                        self::$Host,
                        $Task,
                        $TaskType,
                        $Image,
                        $MulticastSession,
                        (string)self::$remoteaddr,
                        self::$renderOnly,
                        !self::$renderOnly && null === $winpe,
                        $refusedNodeIDs
                    );
                } catch (ArchivePreparing $e) {
                    $this->_printArchivePreparing($e->getMessage());
                    return;
                } catch (DeployRefused $e) {
                    // Require Verified and no verified node. A WIM deploy
                    // whose new copy is still being verified on a node the
                    // refusal was about waits, as the WIM transport guard
                    // does (#3323). Nothing is saved or armed.
                    if (null !== $winpe
                        && self::_wimVerificationPending(
                            $Image,
                            $refusedNodeIDs
                        )
                    ) {
                        $winpe(true);
                        return;
                    }
                    $this->_printDeployRefused($e->getMessage());
                    return;
                }
                if (null !== $winpe) {
                    list($winpeWeb, $winpePin) = $this->_winpeWeb();
                    $verificationPending = false;
                    $reason = self::bindWinpeNode(
                        $Task,
                        $TaskType,
                        $Image,
                        $StorageGroup,
                        $StorageNode,
                        $winpeWeb,
                        $winpePin,
                        $verificationPending
                    );
                    if ('' !== $reason) {
                        if ($verificationPending) {
                            $winpe(true);
                        } else {
                            $this->_printDeployRefused($reason);
                        }
                        return;
                    }
                    // Armed as a FOS boot is (#2607), below.
                    TaskBootArm::arm(
                        (int)$Task->get('id'),
                        (string)self::$remoteaddr,
                        true,
                        (string)self::$Host->get('name')
                    );
                    // The host and the task that this boot is for (#4563).
                    $winpe(false, [
                        WinpeConfig::MAC_FIELD => strtolower(self::taskMac(self::$Host)),
                        WinpeConfig::TASK_FIELD => (string)(int)$Task->get('id'),
                    ]);
                    return;
                }
            }
            // Read-only: the node, group, hooks and task saves are above.
            try {
                $kernelArgsArray = self::taskKernelArgs(
                    $Task,
                    $TaskType,
                    isset($Image) ? $Image : null,
                    isset($StorageNode) ? $StorageNode : null,
                    isset($MulticastSession) ? $MulticastSession : null,
                    self::_extraArgs()
                );
            } catch (DeployRefused $e) {
                $this->_printDeployRefused($e->getMessage());
                return;
            } catch (\PDOException $e) {
                self::logFault($e->getMessage());
                $this->_printDeployRefused(_('The server could not resolve the image storage.'));
                return;
            }
            // The first IP that boots a task owns its FOS secrets (#2607).
            // After every DeployRefused return above: a refused deploy never
            // boots FOS. This is a new boot of the task, so a boot from the
            // same IP (the capsule reboot of a firmware-first deploy) gets
            // the secrets again, and a boot from another IP is logged and
            // changes nothing. A raw UPDATE, not $Task->save().
            // A TFTP render is not a boot of the task: it arms nothing (#2991).
            if (!self::$renderOnly) {
                TaskBootArm::arm(
                    (int)$Task->get('id'),
                    (string)self::$remoteaddr,
                    true,
                    (string)self::$Host->get('name')
                );
            }
            if ($Task->get('typeID') == 4) {
                // Memtest is a memdisk image, not a kernel-and-init
                // chain, so none of the arguments computed above apply to
                // it and the renderer is handed no argument set at all.
                $this->_printMemtestTasking();
            } else {
                // ENROLL_SECUREBOOT used to be special-cased here alongside
                // Memtest, chaining straight to _enrollSecureBootChoice() so a
                // scheduled task landed on the same MokManager screen as PXE
                // menu item 14. It now boots FOS instead (mode=enrollsb, schema
                // step 323), which is what lets it enroll automatically in Setup
                // Mode and stage a request non-interactively otherwise -- so it
                // takes the ordinary kernel-chain path like any other task.
                //
                // _enrollSecureBootChoice() and pxeID 14 both stay: chaining
                // directly to MokManager is still how a technician answers a
                // pending request, or enrolls from local FAT media on a machine
                // FOS cannot boot.
                $this->_printTasking($kernelArgsArray);
            }
        }
    }

    /**
     * The storage node, and its group, that this task boot uses.
     *
     * The one choice of getTasking() and of service/hostinfo.php for a
     * locally staged WinPE (#3388), which no boot menu chose a node for. The
     * order: the BOOT_TASK_NEW_SETTINGS hook, a render's recorded node, a
     * multicast site child, a capture's site master, the network scope, the
     * optimal or master pick, the hook again, the overflow step and the
     * verified-copy check. An archived task (#3332) keeps its pinned node
     * instead, saves nothing, and is checked by ArchiveUnicast::forTask().
     * An archived multicast session keeps its sender, and is checked by
     * MulticastSession::archivedSource().
     *
     * @param object      $Host             the booting host; a hook may
     *                                      replace it
     * @param object      $Task             the host's task
     * @param object      $TaskType         its type; a hook may replace it
     * @param Image       $Image            the image the task uses
     * @param object|null $MulticastSession the task's session
     * @param string      $ip               the booting client's address
     * @param bool        $renderOnly       keep the recorded node and move
     *                                      nothing (#2991)
     * @param bool        $save             whether to save the node on the
     *                                      task as it is chosen
     * @param int[]       $refusedNodeIDs   set when this throws: the nodes
     *                                      the refusal was about (#3323)
     *
     * @throws ArchivePreparing while the archive of the task is prepared
     * @throws DeployRefused    under Require Verified, with no verified node,
     *                          and for an archive that is unavailable
     *
     * @return array [group, node, multicast session]
     */
    public static function chooseTaskNode(
        &$Host,
        $Task,
        &$TaskType,
        $Image,
        $MulticastSession,
        string $ip,
        bool $renderOnly,
        bool $save,
        array &$refusedNodeIDs = []
    ): array {
        if ((int)$Task->get('capturePathID') > 0) {
            try {
                $node = $Task->pinnedCaptureNode();
            } catch (\RuntimeException $e) {
                throw new DeployRefused($e->getMessage(), 0, $e);
            }
            return [new StorageGroup($node->get('storagegroupID')), $node, $MulticastSession];
        }
        // Read before the hooks, which may replace the task type.
        $imagingTasks = $TaskType->isImagingTask();
        $archived = ArchiveUnicast::selected($Task);
        $archiveMulticast = $MulticastSession
            && null !== $MulticastSession->archiveGeneration();
        $StorageGroup = null;
        $StorageNode = null;
        self::$HookManager->processEvent(
            'BOOT_TASK_NEW_SETTINGS',
            [
                'Host' => &$Host,
                'StorageNode' => &$StorageNode,
                'StorageGroup' => &$StorageGroup,
                'TaskType' => &$TaskType
            ]
        );
        // A multicast client in a network scope moves into a child of
        // its session that a site node sends (#2892). A plugin's node
        // from the first hook wins, so this runs only when that hook
        // left none. On a hit the node, the group and the session are
        // the child's, and the master pick below is skipped.
        // #2991: only a live boot request from the client chooses or
        // changes the task's node. A render-only pass (a TFTP file)
        // keeps the recorded node and group, never moves the task into
        // a child, never saves, and never arms the boot token.
        if ($archived) {
            [$StorageNode, $StorageGroup] = self::_pinnedArchiveNode($Task);
            if (!$StorageNode->isValid()) {
                throw new DeployRefused(_('Archived deployment source is unavailable on this node'));
            }
            // Throws ArchivePreparing while the copy is being made.
            ArchiveUnicast::forTask($Task, $StorageNode, true);
        } elseif ($archiveMulticast) {
            // Throws as forTask() does.
            $MulticastSession->archivedSource();
            [$StorageNode, $StorageGroup] = self::_archiveSender($MulticastSession);
        } elseif ($renderOnly && (!$StorageNode || !$StorageNode->isValid())) {
            $Recorded = new StorageNode($Task->get('storagenodeID'));
            if ($Recorded->isValid()
                && '1' === (string)$Recorded->get('isEnabled')
                && (int)$Task->get('storagegroupID') > 0
                && (int)$Recorded->get('storagegroupID')
                    === (int)$Task->get('storagegroupID')
            ) {
                $StorageNode = $Recorded;
                $StorageGroup = new StorageGroup(
                    $Task->get('storagegroupID')
                );
            }
        }
        if ($MulticastSession && (!$StorageNode || !$StorageNode->isValid())) {
            $childHit = $renderOnly ? null : self::multicastSiteChild(
                $Task,
                $TaskType,
                $Image,
                $MulticastSession,
                $ip,
                $Host
            );
            if ($childHit) {
                list($StorageGroup, $StorageNode, $MulticastSession) = $childHit;
            } elseif ($MulticastSession->siteNode()) {
                // The task is already in a child (a host that boots
                // again): it keeps the site node and its group.
                $StorageNode = $MulticastSession->siteNode();
                $StorageGroup = new StorageGroup(
                    $MulticastSession->get('storagegroupID')
                );
            }
        }
        if (!$StorageGroup || !$StorageGroup->isValid()) {
            $StorageGroup = $Image->getStorageGroup();
        }
        $getter = 'getOptimalStorageNode';
        if ($Task->isCapture()
            || $TaskType->isCapture()
        ) {
            // A capture goes to the master of the host's site, when
            // that master is in one of the image's groups, and
            // otherwise to the master of the image's primary group
            // (#2961). The task records the site's group, so check-out
            // finds the same node. When the capture lands, that group
            // holds the newest copy and replication copies from it
            // (ImageSource, ADR 0060). A node a plugin set in the
            // first hook wins, as for a deploy.
            $captureHit = null;
            if (!$StorageNode || !$StorageNode->isValid()) {
                $captureHit = self::captureSiteMaster(
                    $Image,
                    $ip,
                    $Host
                );
            }
            if ($captureHit) {
                list($StorageGroup, $StorageNode) = $captureHit;
            } else {
                $StorageGroup = $Image->getPrimaryStorageGroup();
            }
            $getter = 'getMasterStorageNode';
        }
        if ($TaskType->isMulticast()) {
            $getter = 'getMasterStorageNode';
        }
        // The image a deploy reads, for the deploy policy (#2429).
        // Null for a capture and for a task that images nothing: the
        // policy is about the copy a deploy reads.
        $deployImageID = DeployPolicy::deployImageID(
            $imagingTasks,
            $Task,
            $TaskType,
            $Image
        );
        // The least-loaded site node of the client's network scope,
        // when the image can use one. A plugin's node from the first
        // hook wins, so this runs only when that hook left none. FOS
        // mounts `storage=` once, so a client on a remote site must
        // get its site's node now: it cannot move later without
        // crossing the WAN. Only an imaging deploy takes it (the
        // overflow gate below): capture and multicast use a master
        // (captureSiteMaster() for a capture, #2961), and a debug,
        // wipe or inventory boot keeps today's node.
        $scopeNodeID = 0;
        if ((!$StorageNode || !$StorageNode->isValid())
            && 'getOptimalStorageNode' === $getter
        ) {
            // A render has no client address: the host's pin wins, else
            // the address the task booted from (#2991). This only
            // shapes the file's storage= line when the recorded node
            // is unusable; nothing is saved.
            $scopeHit = self::scopeNodeFor(
                $Task,
                $TaskType,
                $Image,
                $renderOnly
                    ? (string)$Task->get('bootIP')
                    : $ip,
                $Host
            );
            if ($scopeHit) {
                list($StorageGroup, $StorageNode) = $scopeHit;
                $scopeNodeID = (int)$StorageNode->get('id');
            }
        }
        if (!$StorageNode || !$StorageNode->isValid()) {
            try {
                // A null image id is the old, unfiltered pick.
                $StorageNode = 'getOptimalStorageNode' === $getter
                    ? $StorageGroup->getOptimalStorageNode($deployImageID)
                    : $StorageGroup->{$getter}();
            } catch (DeployRefused $e) {
                $refusedNodeIDs = array_map('intval', (array)$StorageGroup->deployNodeIDs());
                throw $e;
            }
        }
        if (!$archived && $save) {
            if ($Task->get('storagenodeID') != $StorageNode->get('id')) {
                $Task->set('storagenodeID', $StorageNode->get('id'));
            }
            if ($Task->get('storagegroupID') != $StorageGroup->get('id')) {
                $Task->set('storagegroupID', $StorageGroup->get('id'));
            }
            self::_saveTaskNode($Task);
        }
        self::$HookManager->processEvent(
            'BOOT_TASK_NEW_SETTINGS',
            [
                'Host' => &$Host,
                'StorageNode' => &$StorageNode,
                'StorageGroup' => &$StorageGroup,
                'TaskType' => &$TaskType
            ]
        );
        // An archived task keeps the node pinned when it was made
        // (#3332): a node a listener set again here is replaced, not
        // refused. The node is read again, so a change the listener
        // made to the object cannot reach the hand-off check below.
        if ($archived) {
            [$StorageNode, $StorageGroup] = self::_pinnedArchiveNode($Task);
        } elseif ($archiveMulticast) {
            [$StorageNode, $StorageGroup] = self::_archiveSender($MulticastSession);
        }
        // A location with no node of its own gets a pick that does not know the
        // image. It is picked again when it cannot serve the image (#4172).
        if (!$archived && 'getOptimalStorageNode' === $getter && null !== $deployImageID) {
            try {
                $StorageNode = StorageGroup::repick($StorageNode, $deployImageID);
            } catch (DeployRefused $e) {
                $refusedNodeIDs = array_map('intval', (array)(new StorageGroup($StorageNode->get('storagegroupID')))->deployNodeIDs());
                throw $e;
            }
        }
        // The node chosen here is the node the client images from:
        // getTasking() puts it in `storage=`, and FOS never asks again.
        // So a unicast deploy whose node is over capacity moves now,
        // to a free node in the same group (forums 18310). This runs
        // after the second hook because a plugin, such as a location
        // with a fixed node, sets the node again there. Captures and
        // multicast stay on the master. A node the scope chose is not
        // moved while it is still the node after the second hook: the
        // scope already took the least-loaded site node, so when it is
        // full every site node is, and its clients queue at check-in.
        // Overflow picks any node in the group, which can be another
        // site across the WAN. A plugin that sets another node in
        // either hook gets the overflow step as before.
        if (!$archived && !$renderOnly
            && 'getOptimalStorageNode' === $getter
            && $imagingTasks
            && !($scopeNodeID
                && (int)$StorageNode->get('id') === $scopeNodeID)
        ) {
            $Overflow = $StorageGroup->getOverflowNode(
                $StorageNode,
                $Host->get('id'),
                $deployImageID
            );
            if ($Overflow) {
                $StorageNode = $Overflow;
            }
        }
        // The node is final. A capture with a pin came back at the start, so
        // this one goes to the node's own store. Refused here when its image
        // is on a pool of this node, such as one assigned after the task was
        // made, or the checkout would refuse the whole upload (#3128).
        if ('getMasterStorageNode' === $getter && !$TaskType->isMulticast()) {
            StoragePaths::assertCaptureStore($Image, $StorageNode, 0);
        }
        // The task records the node the client will actually use,
        // so slot counts and the task list match the real load.
        if (!$archived && $save
            && $Task->get('storagenodeID') != $StorageNode->get('id')
        ) {
            $Task->set('storagenodeID', $StorageNode->get('id'));
            self::_saveTaskNode($Task);
        }
        // The hand-off (#2429): the node is final. getTasking() gives it
        // to FOS on the kernel line. A plugin's node from either
        // hook, a scope node and an overflow node all end up here, so
        // this is the guarantee that FOS never mounts a node without
        // a verified copy under Require Verified. Warn is not logged
        // here: TaskQueue::checkIn writes the one line of a deploy.
        if ($archived) {
            try {
                ArchiveUnicast::forTask($Task, $StorageNode, true);
            } catch (ArchivePreparing $e) {
                // Only the first check above shows the waiting screen.
                throw new DeployRefused($e->getMessage(), 0, $e);
            }
        } elseif (!$archiveMulticast && null !== $deployImageID) {
            try {
                DeployPolicy::assertNodeVerified(
                    $Image,
                    $StorageNode,
                    $TaskType->isMulticast()
                );
            } catch (DeployRefused $e) {
                $refusedNodeIDs = [(int)$StorageNode->get('id')];
                throw $e;
            }
        }
        return [$StorageGroup, $StorageNode, $MulticastSession];
    }

    /**
     * Binds a WinPE task to its chosen node, or says why it cannot.
     *
     * getTasking() and service/hostinfo.php (#3388) both ask this before
     * the script gets anything. A refusal by the transport guard leaves the
     * task's node and group as they were.
     *
     * @param object $Task         the task
     * @param object $TaskType     its type
     * @param object $Image        its image
     * @param object $StorageGroup the chosen group
     * @param object $StorageNode  the chosen node
     * @param string $web          the web address WinPE gets
     * @param string $pin          the bare TLS pin WinPE gets
     * @param bool|null $verificationPending pass false to learn whether the
     *                             refusal is an open verification request (#3323)
     *
     * @return string '' when bound, else the refusal
     */
    public static function bindWinpeNode(
        $Task,
        $TaskType,
        $Image,
        $StorageGroup,
        $StorageNode,
        string $web,
        string $pin,
        ?bool &$verificationPending = null
    ): string {
        if (!$StorageGroup->isValid() || !$StorageNode->isValid()
            || '1' !== (string)$StorageNode->get('isEnabled')
            || (int)$StorageGroup->get('id') !== (int)$StorageNode->get('storagegroupID')
        ) {
            return _('No eligible storage node for the WinPE task.');
        }
        $previousNodeID = $Task->get('storagenodeID');
        $previousGroupID = $Task->get('storagegroupID');
        $moved = (int)$previousNodeID !== (int)$StorageNode->get('id')
            || (int)$previousGroupID !== (int)$StorageGroup->get('id');
        // Set before the transport guard: it checks that the
        // node is the task's, as the token classes do later.
        $Task->set('storagenodeID', $StorageNode->get('id'))
            ->set('storagegroupID', $StorageGroup->get('id'));
        // The transport guard (#3029 U2), before anything is
        // written: the node serves HTTPS with a pin; a capture
        // node accepts HTTPS captures into its root path; a
        // deploy node holds a verified copy of this generation.
        $reason = ImagingEngine::wimTransportRefusal(
            $Task,
            $TaskType,
            $Image,
            $StorageNode,
            $web,
            $pin,
            [],
            $verificationPending
        );
        if ('' !== $reason) {
            $Task->set('storagenodeID', $previousNodeID)
                ->set('storagegroupID', $previousGroupID);
            return $reason;
        }
        if ($moved && !self::_saveTaskNode($Task)) {
            return _('Could not bind the WinPE task to its storage node.');
        }
        return '';
    }

    /**
     * The site node a booting client deploys from, and its group.
     *
     * The one rule both deploy paths share: getTasking() for a host with a
     * task, and IpxeBootMenu::falseTasking() for a pending host or a boot
     * PIN. The scope that holds the address has a set of site nodes: its
     * explicit list, or else every node whose address is inside its network
     * (NetworkScopes::siteNodeIDs()). A node counts in any storage group the
     * image is assigned to, because a multi-site install gives each site its
     * own group. The candidates are the (group, node) pairs, the image's
     * primary group first, then the rest in the order the image lists them,
     * each with the set nodes that group finds eligible. The candidate with
     * the lowest client load wins, and a tie keeps the candidate order. The
     * caller then boots with its group, so the task's storagegroupID matches
     * its node.
     *
     * @param Image         $Image  the image to deploy
     * @param string        $ip     the booting client's address
     * @param array         $prefer node ids that win over a lower load, when
     *                              one of them is eligible (#2892)
     * @param callable|null $accept fn(StorageGroup, StorageNode): bool, a
     *                              candidate it refuses is dropped (#2892)
     * @param Host|null     $Host   the booting host when known: the scope it
     *                              is pinned to wins over its address
     *                              (#2959)
     * @param bool          $archivedMulticast true for an archived
     *                              multicast: the Current copy on a node is
     *                              not what it sends, so Require Verified
     *                              does not filter the set
     * @param bool          $unicastImaging true for a unicast deploy: the
     *                              extra addresses of a node count too
     *                              (#4182, _imagingSiteNodeIDs())
     *
     * @return array|null [StorageGroup, StorageNode], null when no scope
     *                    holds the address, its set is empty, or no group
     *                    of the image finds a set node eligible
     */
    public static function scopeNode(
        Image $Image,
        string $ip,
        array $prefer = [],
        ?callable $accept = null,
        ?Host $Host = null,
        bool $archivedMulticast = false,
        bool $unicastImaging = false
    ): ?array {
        $siteNodeIDs = $unicastImaging
            ? self::_imagingSiteNodeIDs($Image, $ip, $Host)
            : NetworkScopes::siteNodeIDsForHost($Host, $ip);
        // No scope, or an empty set: no scope hit, and no verification query.
        if ([] === $siteNodeIDs) {
            return null;
        }
        // Under Require Verified only a site node with a verified copy of the
        // image counts (#2429). When none does, no scope hit: the caller
        // takes the group pick, which applies the same rule.
        if (!$archivedMulticast) {
            $siteNodeIDs = DeployPolicy::filterCandidates(
                (int)$Image->get('id'),
                $siteNodeIDs
            );
        }
        if ([] === $siteNodeIDs) {
            return null;
        }
        $groups = [$Image->getStorageGroup()];
        $seen = [(int)$groups[0]->get('id')];
        foreach ((array)$Image->get('storagegroups') as $groupID) {
            if (in_array((int)$groupID, $seen, true)) {
                continue;
            }
            $seen[] = (int)$groupID;
            $groups[] = new StorageGroup($groupID);
        }
        // An archived generation is not in the store of the Current image.
        $servable = $archivedMulticast ? array_map('intval', $siteNodeIDs) : null;
        $best = null;
        $bestLoad = 0.0;
        $bestPreferred = null;
        $bestPreferredLoad = 0.0;
        foreach ($groups as $group) {
            foreach ($siteNodeIDs as $nodeID) {
                $node = $group->preferredNode($nodeID);
                if (!$node) {
                    continue;
                }
                // Nor a node whose storage pool cannot serve it (#4172). Read
                // once, and only when a site node is eligible.
                $servable = $servable ?? StoragePaths::servableNodes((int)$Image->get('id'), $siteNodeIDs);
                if (!in_array((int)$nodeID, $servable, true)) {
                    continue;
                }
                if (null !== $accept && !$accept($group, $node)) {
                    continue;
                }
                $load = (float)$node->getClientLoad();
                // Strictly lower only: a tie keeps the earlier candidate.
                if (null === $best || $load < $bestLoad) {
                    $best = [$group, $node];
                    $bestLoad = $load;
                }
                if (in_array((int)$nodeID, $prefer, true)
                    && (null === $bestPreferred || $load < $bestPreferredLoad)
                ) {
                    $bestPreferred = [$group, $node];
                    $bestPreferredLoad = $load;
                }
            }
        }
        return $bestPreferred ?? $best;
    }

    /**
     * The site nodes of a unicast deploy or a capture (#4182).
     *
     * An extra address of a node counts too, because FOS mounts the node over
     * NFS at that address (nodeAddressForClient()). HTTPS and WIM use the
     * primary address only. So a node that only an extra address puts in the
     * scope is left out for a WIM image, and when it can serve HTTPS
     * (StorageNode::canServeHttps(), #4193). An upload over HTTPS needs the
     * same, so a capture has no rule of its own.
     *
     * @param Image     $Image the image
     * @param string    $ip    the booting client's address
     * @param Host|null $Host  the booting host when known (#2959)
     *
     * @return int[] node ids, ascending
     */
    private static function _imagingSiteNodeIDs(Image $Image, string $ip, ?Host $Host): array
    {
        if (ImagingEngine::WIM === $Image->get('engine')) {
            return NetworkScopes::siteNodeIDsForHost($Host, $ip);
        }
        $siteNodeIDs = NetworkScopes::siteNodeIDsForHost($Host, $ip, true);
        $byExtraOnly = array_diff($siteNodeIDs, NetworkScopes::siteNodeIDsForHost($Host, $ip));
        if ([] === $byExtraOnly) {
            return $siteNodeIDs;
        }
        $overHttps = array_filter(
            $byExtraOnly,
            static function (int $nodeID): bool {
                $node = new StorageNode($nodeID);
                // Looked up already for the scope: this makes no new lookup.
                $addresses = NetworkScopes::addressesByNode([$nodeID => ['address' => $node->get('ip')]]);
                return StorageNode::canServeHttps(
                    1 === (int)$node->get('serveHttps'),
                    (string)$node->get('tlsPin'),
                    $addresses[$nodeID]
                );
            }
        );
        return array_values(array_diff($siteNodeIDs, $overHttps));
    }

    /**
     * The site child a multicast client boots into, when it takes one (#2892).
     *
     * The deploy path's scope rule, for multicast: the client's network scope
     * names site nodes, and a node that can send gets a child of the client's
     * session, so the stream reaches the site over its own LAN and not over
     * the WAN. A session with a name that people join (sessclients), a child
     * itself, a session past its window, a node that is the master of the
     * session's group, and a node with no address in the session's IP family
     * all keep the client in the parent. A node that already holds a child of
     * this session wins over a lighter one, so one site makes one child.
     * The task moves to the child here: its association row, its lasting
     * link, and nothing else. The caller saves the node and group on the task.
     *
     * @param object $Task             the host's task
     * @param object $TaskType         the task's type
     * @param Image  $Image            the session's image
     * @param object|null $MulticastSession the session the task is in now
     * @param string $ip               the booting client's address
     * @param Host|null $Host          the booting host when known: the scope
     *                                 it is pinned to wins (#2959)
     *
     * @return array|null [StorageGroup, StorageNode, child session]; null
     *                    keeps the client in the session it is in
     */
    public static function multicastSiteChild(
        $Task,
        $TaskType,
        Image $Image,
        $MulticastSession,
        string $ip,
        ?Host $Host = null
    ): ?array {
        if (!$TaskType->isMulticast()
            || !$TaskType->isImagingTask()
            || $Task->isCapture()
            || $TaskType->isCapture()
            || !$MulticastSession
            || !$MulticastSession->isValid()
            || (int)$MulticastSession->get('parentID') > 0
            || (int)$MulticastSession->get('sessclients') > 0
            || !$MulticastSession->windowIsOpen()
        ) {
            return null;
        }
        $parentID = (int)$MulticastSession->get('id');
        $family = (int)$MulticastSession->get('family');
        // The master of the session's group, asked for once and only when a
        // scope has a node to test: a client in no scope never probes it.
        $masterID = null;
        $hit = self::scopeNode(
            $Image,
            $ip,
            MulticastSession::childNodeIDs($parentID),
            function ($group, $node) use (&$masterID, $family, $MulticastSession) {
                if (null === $masterID) {
                    try {
                        $masterID = (int)(
                            new StorageGroup($MulticastSession->get('storagegroupID'))
                        )->getMasterStorageNode()->get('id');
                    } catch (\Exception $e) {
                        // No master answers: the usual path reports it.
                        $masterID = 0;
                    }
                }
                if (0 === $masterID || (int)$node->get('id') === $masterID) {
                    return false;
                }
                // sessionNodeAddress() throws when the node has no address in
                // the session's family.
                try {
                    self::sessionNodeAddress(
                        $node->get('id'),
                        trim($node->get('ip')),
                        $family
                    );
                } catch (\Exception $e) {
                    return false;
                }
                return true;
            },
            $Host
        );
        if (!$hit) {
            return null;
        }
        list($group, $node) = $hit;
        // The task moves into the child inside childFor(), before its lock is
        // released, so a new child is never seen with no task.
        $Child = MulticastSession::childFor(
            $MulticastSession,
            $node,
            $group,
            (int)$Task->get('id')
        );
        if (!$Child) {
            return null;
        }
        return [$group, $node, $Child];
    }

    /**
     * The master of the host's site that a capture goes to (#2961).
     *
     * The scope that holds the address, or the one the host is pinned to,
     * has a set of site nodes. The first of them, lowest id first, that is
     * enabled, a master and online, and whose group is one of the image's
     * groups, takes the capture. A site node that is not a master, a master
     * that is down, or a master of a group the image lacks is skipped. So is
     * a master where the image is on a storage pool, or has no store that can
     * be used: only the node that was checked when the task was made can have
     * the pool pinned (#3128). The caller falls back to the master of the
     * image's primary group when none qualifies.
     *
     * @param Image     $Image the image to capture
     * @param string    $ip    the booting client's address
     * @param Host|null $Host  the booting host when known: the scope it is
     *                         pinned to wins (#2959)
     *
     * @throws DeployRefused when the store of the image cannot be read
     *
     * @return array|null [StorageGroup, StorageNode], null when there is no
     *                    site master to use
     */
    public static function captureSiteMaster(
        Image $Image,
        string $ip,
        ?Host $Host = null
    ): ?array {
        $siteNodeIDs = self::_imagingSiteNodeIDs($Image, $ip, $Host);
        if ([] === $siteNodeIDs) {
            return null;
        }
        $imageGroups = array_map('intval', (array)$Image->get('storagegroups'));
        foreach ($siteNodeIDs as $nodeID) {
            $node = new StorageNode($nodeID);
            if (!$node->isValid()
                || 1 !== (int)$node->get('isEnabled')
                || 1 !== (int)$node->get('isMaster')
                || !$node->get('online')
            ) {
                continue;
            }
            $groupID = (int)$node->get('storagegroupID');
            if (!in_array($groupID, $imageGroups, true)) {
                continue;
            }
            try {
                if (null !== StoragePaths::capturePlacement($Image, $node)) {
                    continue;
                }
            } catch (\PDOException $e) {
                self::logFault($e->getMessage());
                throw new DeployRefused(_('The server could not resolve the image storage.'), 0, $e);
            } catch (\RuntimeException $e) {
                // The image moves there, or its store is off.
                continue;
            }
            return [new StorageGroup($groupID), $node];
        }
        return null;
    }

    /**
     * The site node for a task, when its type takes one.
     *
     * The one gate for "this boot takes a site node": an imaging task that
     * is not a capture (Task or TaskType) and not multicast. Capture and
     * multicast use a master (captureSiteMaster() for a capture, #2961); a
     * debug, wipe or inventory boot keeps today's node. getTasking() and
     * service/hostinfo.php both call this.
     *
     * @param object $Task     the host's task
     * @param object $TaskType the task's type
     * @param Image  $Image    the image to deploy
     * @param string $ip       the booting client's address
     * @param Host|null $Host  the booting host when known: the scope it is
     *                         pinned to wins (#2959)
     *
     * @return array|null [StorageGroup, StorageNode], null when the type
     *                    takes no site node or scopeNode() finds none
     */
    public static function scopeNodeFor(
        $Task,
        $TaskType,
        Image $Image,
        string $ip,
        ?Host $Host = null
    ): ?array {
        if (!$TaskType->isImagingTask()
            || $Task->isCapture()
            || $TaskType->isCapture()
            || $TaskType->isMulticast()
        ) {
            return null;
        }
        return self::scopeNode($Image, $ip, [], null, $Host, false, true);
    }

    /**
     * The image a task images with, once the multicast session is known.
     *
     * A multicast session carries the image its stream sends. When the task
     * names another image, the session wins: the task follows it, and the
     * image comes back as the session's. The host keeps its own assigned
     * image (#2213). The boot menu and
     * service/hostinfo.php both call this before taskKernelArgs(), so the
     * kernel line and the reply name the image the stream carries. It sets
     * the values only. The caller saves the task: getTasking() does so below,
     * and hostinfo.php saves when the image changed.
     *
     * @param object      $Task             the host's task
     * @param object|null $MulticastSession the session, null when not multicast
     * @param object      $Image            the image the task names
     *
     * @return object the image to use
     */
    public static function reconcileMulticastImage($Task, $MulticastSession, $Image)
    {
        if (!$MulticastSession || !$MulticastSession->isValid()) {
            return $Image;
        }
        $mcImgID = $MulticastSession->get('image');
        if ($Task->get('imageID') == $mcImgID) {
            return $Image;
        }
        $Task->set('imageID', $mcImgID);
        return new Image($mcImgID);
    }

    /**
     * The values of an image that its kernel arguments are built from.
     *
     * A setting recorded with an archived generation wins over the image's.
     *
     * @param Image $Image    the image
     * @param array $settings the settings recorded with an archived
     *                        generation; empty for Current
     * @param mixed $pigz     the FOG_PIGZ_COMP setting
     *
     * @return array imgFormat, imgType, imgPartitionType, osid, osfamily and
     *               PIGZ_COMP, in that order
     */
    protected static function imageValues($Image, array $settings, $pigz): array
    {
        $imgFormat = (int)(array_key_exists('format', $settings) ? $settings['format'] : $Image->get('format'));
        $imgType = isset($settings['imageTypeID'])
            ? (new \FOG\Items\ImageType((int)$settings['imageTypeID']))->get('type')
            : $Image->getImageType()->get('type');
        $imgPartitionType = isset($settings['imagePartitionTypeID'])
            ? (new \FOG\Items\ImagePartitionType((int)$settings['imagePartitionTypeID']))->get('type')
            : $Image->getPartitionType();
        // A recorded null is the generation's own unset OS: send an empty
        // osid, as an image with no OS gets (fos#300), not the current OS.
        if (array_key_exists('osID', $settings)) {
            $osid = (int)$settings['osID'] ?: '';
            $osfamily = $osid ? (new \FOG\Items\OS($osid))->get('family') : '';
        } else {
            $osid = (int)$Image->get('osID') ?: '';
            $osfamily = $Image->getOSFamily();
        }
        $compress = array_key_exists('compress', $settings) ? $settings['compress'] : $Image->get('compress');
        if (is_numeric($compress) && $compress > -1) {
            $pigz = $compress;
        }
        if (in_array($imgFormat, [0, 1, 2, 3, 4], true) && $pigz > 9) {
            $pigz = 9;
        }
        return [$imgFormat, self::typeCode($imgType), self::typeCode($imgPartitionType), $osid, $osfamily, $pigz];
    }

    /**
     * The kernel arguments that name an archived source and its image.
     *
     * Printed last, so no task type, site or host argument changes them.
     *
     * @param string $storage   the storage= value
     * @param string $storageip the node address
     * @param string $img       the img= value
     * @param int    $imgid     the image ID
     * @param array  $values    what imageValues() returned
     *
     * @return string[]
     */
    protected static function archiveArgs(string $storage, string $storageip, string $img, int $imgid, array $values): array
    {
        list($imgFormat, $imgType, $imgPartitionType, $osid, $osfamily, $PIGZ_COMP) = $values;
        return [
            "ftp=$storageip",
            "storage=$storage",
            "storageip=$storageip",
            "img=$img",
            "imgid=$imgid",
            "imgFormat=$imgFormat",
            "imgType=$imgType",
            "imgPartitionType=$imgPartitionType",
            "osid=$osid",
            "osfamily=$osfamily",
            "PIGZ_COMP=-$PIGZ_COMP",
        ];
    }

    /**
     * The kernel argument that tells FOS to remove dead UEFI boot entries
     * after a deploy (#3567).
     *
     * Off sends nothing, so the line of an image without the option does not
     * change. FOS never deploys a WIM image, so its stored value is ignored.
     * The caller makes sure that the task is a deploy.
     *
     * @param Image $Image the image
     *
     * @return array one element for flattenKernelArgs()
     */
    protected static function cleanBootEntriesArg($Image): array
    {
        return [
            'value' => 'cleanbootentries=1',
            'active' => (1 === (int)$Image->get('cleanBootEntries')
                || in_array($Image->get('cleanBootEntries'), [2, '2'], true))
                && ImagingEngine::WIM !== $Image->get('engine'),
        ];
    }

    /**
     * The additional opt-in flag. Older FOS still gets the conservative flag.
     *
     * @param Image $Image the image
     *
     * @return array one element for flattenKernelArgs()
     */
    protected static function cleanOrphanedBootEntriesArg($Image): array
    {
        return [
            'value' => 'cleanorphanedbootentries=1',
            'active' => in_array($Image->get('cleanBootEntries'), [2, '2'], true)
                && ImagingEngine::WIM !== $Image->get('engine'),
        ];
    }

    /**
     * The kernel argument that tells FOS to turn Fast Startup off in the
     * deployed Windows (#4014).
     *
     * Off sends nothing. A WIM image sends wimfaststartupoff to the WinPE
     * script instead, see wimApplyValues(). The caller makes sure that the
     * task is a deploy.
     *
     * @param Image $Image the image
     *
     * @return array one element for flattenKernelArgs()
     */
    protected static function fastStartupOffArg($Image): array
    {
        return [
            'value' => 'faststartupoff=1',
            'active' => in_array($Image->get('wimFastStartupOff'), [1, '1'], true)
                && ImagingEngine::WIM !== $Image->get('engine'),
        ];
    }

    /**
     * What the WinPE script needs to apply the WIM file of a task, by the
     * name it reads. '' is a value that does not apply: the kernel line and
     * service/hostinfo.php leave it out.
     *
     * service/winpe/taskinfo.php sends the same values to a computer with no
     * host record (#3576).
     *
     * @param object $Task  the task
     * @param object $Image its image, which holds the file
     *
     * @return array<string, string>
     */
    public static function wimApplyValues($Task, $Image): array
    {
        // The task of an edition has its own index and size (#3571). Only an
        // imported file has a size here. Without it, the script reads the
        // image.json of a capture.
        $source = WimEdition::isTask($Task) ? $Task : $Image;
        $bytes = (int)$source->get('wimAppliedBytes');
        return [
            'wimindex' => (string)(int)$source->get('wimIndex'),
            'wimappliedbytes' => $bytes > 0 ? (string)$bytes : '',
            'wimrecovery' => 1 === (int)$Image->get('wimRecovery') ? '1' : '',
            'wimfaststartupoff' => 1 === (int)$Image->get('wimFastStartupOff') ? '1' : '',
        ];
    }

    /**
     * Compute the task variables of a tasked host's kernel line.
     *
     * getTasking() chooses the storage node and group, runs the hooks and
     * saves the task. This method only reads, so the boot menu and
     * service/hostinfo.php build the variables from one source and cannot
     * drift apart (ADR 0023).
     *
     * @param object      $Task             the host's task
     * @param object      $TaskType         the task's type
     * @param object|null $Image            the task's image, used by init tasks
     * @param object|null $StorageNode      the chosen node, used by init tasks
     * @param object|null $MulticastSession the multicast session, when multicast
     * @param string $extraArgs        the extraargs the chain arrived with
     * @param string $runner           the runner: the boot menu boots FOS;
     *                                 hostinfo.php passes the one its
     *                                 request declared (#3029)
     *
     * @return array the argument set, for flattenKernelArgs()
     */
    public static function taskKernelArgs(
        $Task,
        $TaskType,
        $Image,
        $StorageNode,
        $MulticastSession,
        $extraArgs,
        string $runner = ImagingEngine::RUNNER_FOS
    ) {
        $imagingTasks = $TaskType->isImagingTask();
        $archive = ArchiveUnicast::selected($Task) ? ArchiveUnicast::forTask($Task, $StorageNode, true) : null;
        $archiveMulticast = $MulticastSession && null !== $MulticastSession->archiveGeneration();
        if ($archiveMulticast) {
            // The task, so hostinfo.php still answers a client that finishes
            // after the session completed. getTasking() has its own check.
            $archive = $MulticastSession->archivedSource(
                $StorageNode ? (int)$StorageNode->get('id') : 0,
                (int)$Task->get('id')
            );
        }
        $archiveArgs = [];
        $managedArgs = [];
        if (null !== $archive) {
            ArchiveUnicast::assertRunner($runner);
        } elseif ($imagingTasks || $TaskType->isMulticast()) {
            ImagingEngine::assertAllowed($Image, $TaskType->isMulticast(), $runner, (bool)$TaskType->isCapture());
        }
        if ($TaskType->isInitNeededTasking()) {
            // No OS (a task with no image, or an image with no OS set) sends
            // an empty osid, not 0: FOS treats any id it is given as one to
            // resolve, and a Debug task then failed on "Invalid OS ID (0)"
            // (fos#300).
            $osid = (int)$Image->get('osID') ?: '';
            $osfamily = $Image->getOSFamily();
            $storage = '';
            $img = '';
            $imgFormat = '';
            $imgType = '';
            $imgPartitionType = '';
            $serviceNames = [
                'FOG_CAPTUREIGNOREPAGEHIBER',
                'FOG_CAPTURE_AUTO_REPAIR',
                'FOG_CAPTURERESIZEPCT',
                'FOG_CHANGE_HOSTNAME_EARLY',
                'FOG_DISABLE_CHKDSK',
                'FOG_DISK_HEALTH_CHECK',
                'FOG_KERNEL_ARGS',
                'FOG_KERNEL_DEBUG',
                'FOG_MULTICAST_RENDEZVOUS',
                'FOG_PIGZ_COMP',
                'FOG_TFTP_HOST',
                'FOG_WIPE_TIMEOUT'
            ];
            list(
                $cappage,
                $capautorepair,
                $capresz,
                $hosterl,
                $chkdsk,
                $diskcheck,
                $kargs,
                $kdebug,
                $mcastrdv,
                $pigz,
                $tftp,
                $timeout
            ) = self::getSetting($serviceNames);
            $shutdown = self::_wantsShutdown($TaskType->get('kernelArgs'))
                || self::_wantsShutdown($extraArgs);
            $globalPIGZ = $pigz;
            $PIGZ_COMP = $globalPIGZ;
            if ($StorageNode instanceof StorageNode && $StorageNode->isValid()) {
                $ip = trim($StorageNode->get('ip'));
                $ftp = $ip;
            }
            if ($imagingTasks) {
                if (!($StorageNode instanceof StorageNode
                    && $StorageNode->isValid())
                ) {
                    throw new \Exception(_('No valid storage nodes found'));
                }
                // A multicast session sent in one IP family (#2152): FOS
                // reaches the node at its literal of that family, for NFS,
                // FTP and the rendezvous check alike. Auto (0) keeps the
                // node's primary address. No address in the family throws,
                // as a missing node does above. With no session, it is the
                // node's address in the client's network (#4182). A TFTP
                // render has no client: the address of the request that made
                // it is the administrator's.
                $primaryIP = trim($StorageNode->get('ip'));
                $ip = $MulticastSession && $MulticastSession->isValid()
                    ? self::sessionNodeAddress(
                        $StorageNode->get('id'),
                        $primaryIP,
                        $MulticastSession->get('family')
                    )
                    : self::nodeAddressForClient(
                        (int)$StorageNode->get('id'),
                        $primaryIP,
                        self::$renderOnly ? '' : (string)self::$remoteaddr
                    );
                $ftp = $ip;
                $root = $archive['root'] ?? null;
                $managedSource = false;
                if (null === $root && $TaskType->isDeploy()) {
                    try {
                        $placement = StoragePaths::placement($Image, $StorageNode, FosTlsPin::ownsHost($primaryIP));
                    } catch (\PDOException $e) {
                        throw $e;
                    } catch (\RuntimeException $e) {
                        throw new DeployRefused(StoragePaths::screenText($e, $StorageNode));
                    }
                    $root = $placement['path'];
                    $managedSource = $placement['managed'];
                }
                // The host is bracketed after escapeshellcmd(), which would
                // put a backslash before each bracket.
                $storage = self::urlHost(escapeshellcmd($ip))
                    . escapeshellcmd(
                        sprintf(
                            ':/%s/%s',
                            trim($root ?? $StorageNode->get('path'), '/'),
                            (
                                $TaskType->isCapture() ?
                                'dev/' :
                                ''
                            )
                        )
                    );
                $storageip = $ip;
                if ($managedSource) {
                    // Keep the managed source after task and host arguments.
                    $managedArgs = ["ftp=$ftp", "storage=$storage", "storageip=$storageip"];
                }
                $mcastrdv = self::mcastRdvForNode($mcastrdv, $storageip);
                // A session a site node sends has no rendezvous: the address
                // is the group master's, and its sender drops the option too
                // (#2892).
                if ($MulticastSession
                    && $MulticastSession->isValid()
                    && $MulticastSession->skipsRendezvous()
                ) {
                    $mcastrdv = '';
                }
                $img = escapeshellcmd(
                    $archive['path'] ?? $Image->get('path')
                );
                $imgid = $Image
                    ->get('id');
                $values = self::imageValues($Image, $archive['settings'] ?? [], $globalPIGZ);
                list(
                    $imgFormat,
                    $imgType,
                    $imgPartitionType,
                    $osid,
                    $osfamily,
                    $PIGZ_COMP
                ) = $values;
                if (null !== $archive) {
                    // Keep the verified source's arguments after any task
                    // type, site or host overrides.
                    $archiveArgs = array_merge(
                        self::archiveArgs($storage, $storageip, $img, (int)$imgid, $values),
                        ['taskinfo=1']
                    );
                }
                // The DISM /Compress level, for the WinPE script only
                // (#3384), the index to apply (#3574), the recovery partition
                // option (#3578) and the Fast Startup option (#3790) of a WIM
                // image. FOS never gets these; fastStartupOffArg() is for it.
                if (!$archiveMulticast && ImagingEngine::WIM === $Image->get('engine')) {
                    $wimcompress = (string)$Image->get('wimCompress');
                    $wim = self::wimApplyValues($Task, $Image);
                }
            } else {
                // These setup so postinit scripts can operate.
                if ($StorageNode instanceof StorageNode
                    && $StorageNode->isValid()
                ) {
                    $ip = trim($StorageNode->get('ip'));
                    $ftp = $ip;
                } else {
                    $ip = $tftp;
                    $ftp = $tftp;
                }
                // Bracketed after escapeshellcmd(), as above.
                $storage = self::urlHost(escapeshellcmd($ip))
                    . escapeshellcmd(
                        sprintf(
                            ':/%s/dev/',
                            trim($StorageNode->get('path'), '/')
                        )
                    );
                $storageip = $ip;
            }
            // The group of the node in `storage=`: FOS fetches the scripts
            // it runs as root from the FOG server for this group
            // (service/fosscripts.php). 0 means no valid node, so no
            // script runs.
            $fosscripts = ($StorageNode instanceof StorageNode
                && $StorageNode->isValid())
                ? (int)$StorageNode->get('storagegroupID')
                : 0;
        }
        if (self::$Host->isValid()) {
            $mac = self::taskMac(self::$Host);
        } else {
            // Same correction as falseTasking(): there is no 'mac'
            // request field to read -- the iPXE menu posts mac0,
            // macboot and mac1..mac7 -- so this arm warned on an
            // undefined index and produced an empty argument.
            $mac = self::$requestMacs[0] ?? '';
        }
        $chkdsk = self::chkdskFlag(isset($chkdsk) ? $chkdsk : 1);
        $MACs = self::$Host->getMyMacs();
        $clientMacs = array_filter(
            (array)self::parseMacList(
                implode(
                    '|',
                    (array)$MACs
                ),
                false,
                true
            )
        );
        $fdrive = self::$Host->get('kernelDevice');
        $imagingTaskActive = (isset($imagingTasks) && $imagingTasks);
        // A source other than the task's own flag asks for the shutdown
        // (#2286). The task flag can change while the task runs, so FOS
        // follows the server for it. These sources are fixed at boot, so
        // FOS must keep the kernel line.
        $shutdownForced = self::_shutdownForced(
            $TaskType->get('kernelArgs'),
            $extraArgs,
            isset($kargs) ? $kargs : '',
            self::$Host->get('kernelArgs')
        );
        // Keep TASK_KEYS in step with the keys in this array.
        $args = [
            "mac=$mac",
            $managedArgs ? '' : "ftp=" . (isset($ftp) ? $ftp : ''),
            $managedArgs ? '' : "storage=" . (isset($storage) ? $storage : ''),
            "fosscripts=" . (isset($fosscripts) ? $fosscripts : 0),
            $managedArgs ? '' : "storageip=" . (isset($storageip) ? $storageip : ''),
            "osid=" . (isset($osid) ? $osid : ''),
            "osfamily=" . (isset($osfamily) ? $osfamily : ''),
            "irqpoll",
            [
                'value' => "mcastrdv=". (isset($mcastrdv) ? $mcastrdv : ''),
                'active' => isset($mcastrdv) && !empty($mcastrdv)
            ],
            [
                'value' => "hostname=" . self::$Host->get('name'),
                'active' => (
                    count($clientMacs ?: []) > 0
                    || (
                        self::$Host->isValid()
                        && self::$Host->get('id') > 0
                    )
                ),
            ],
            [
                'value' => "chkdsk=" . (isset($chkdsk) ? $chkdsk : ''),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => "img=" . (isset($img) ? $img : ''),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => "imgType=" . (isset($imgType) ? $imgType : ''),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => "imgPartitionType=" . (isset($imgPartitionType) ? $imgPartitionType : ''),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => "imgid=". (isset($imgid) ? $imgid : ''),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => "imgFormat=". (isset($imgFormat) ? $imgFormat : ''),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => "PIGZ_COMP=-". (isset($PIGZ_COMP) ? $PIGZ_COMP : '0'),
                'active' => $imagingTaskActive,
            ],
            [
                'value' => 'wimcompress=' . (isset($wimcompress) ? $wimcompress : ''),
                'active' => isset($wimcompress) && '' !== $wimcompress,
            ],
            [
                'value' => 'wimindex=' . ($wim['wimindex'] ?? ''),
                'active' => '' !== ($wim['wimindex'] ?? ''),
            ],
            [
                'value' => 'wimappliedbytes=' . ($wim['wimappliedbytes'] ?? ''),
                'active' => '' !== ($wim['wimappliedbytes'] ?? ''),
            ],
            [
                'value' => 'wimrecovery=' . ($wim['wimrecovery'] ?? ''),
                'active' => '' !== ($wim['wimrecovery'] ?? ''),
            ],
            [
                'value' => 'wimfaststartupoff=' . ($wim['wimfaststartupoff'] ?? ''),
                'active' => '' !== ($wim['wimfaststartupoff'] ?? ''),
            ],
            [
                'value' => 'shutdown=1',
                'active' => $Task->get('shutdown') || (isset($shutdown) ? $shutdown : false),
            ],
            [
                'value' => 'shutdownforced=1',
                'active' => $shutdownForced,
            ],
            [
                'value' => "fdrive=$fdrive",
                'active' => self::$Host->get('kernelDevice'),
            ],
            [
                'value' => 'hostearly=1',
                'active' => (
                    isset($hosterl)
                    && $hosterl
                    && $imagingTaskActive ?
                    true :
                    false
                ),
            ],
            [
                'value' => sprintf(
                    'pct=%d',
                    (
                        isset($capresz)
                        && is_numeric($capresz)
                        && $capresz >= 5
                        && $capresz < 100 ?
                        $capresz :
                        '5'
                    )
                ),
                'active' => $imagingTaskActive && $TaskType->isCapture(),
            ],
            [
                'value' => sprintf(
                    'ignorepg=%d',
                    (
                        isset($cappage) && $cappage ?
                        1 :
                        0
                    )
                ),
                'active' => $imagingTaskActive && $TaskType->isCapture(),
            ],
            [
                // On repairs a damaged partition table, and FOS does that
                // when the argument is absent, so only off is sent.
                'value' => 'captureautorepair=0',
                'active' => $imagingTaskActive && $TaskType->isCapture()
                    && isset($capautorepair) && '0' === (string)$capautorepair,
            ],
            [
                'value' => sprintf(
                    'port=%s',
                    (
                        $TaskType->isMulticast() ?
                        $MulticastSession->get('port') :
                        null
                    )
                ),
                'active' => $TaskType->isMulticast(),
            ],
            [
                // FOS sizes udp-receiver's --start-timeout from this.
                'value' => sprintf(
                    'mcastMaxWait=%d',
                    (
                        $TaskType->isMulticast() ?
                        $MulticastSession->maxwaitMinutes() :
                        0
                    )
                ),
                'active' => $TaskType->isMulticast(),
            ],
            [
                'value' => sprintf(
                    'winuser=%s',
                    self::kernelWord($Task->get('passreset'))
                ),
                'active' => $TaskType->get('id') == '11',
            ],
            [
                'value' => 'isdebug=yes',
                'active' => $Task->get('isDebug'),
            ],
            [
                'value' => 'debug',
                'active' => isset($kdebug) && $kdebug,
            ],
            [
                'value' => 'seconds='. (isset($timeout) ? $timeout : 300),
                'active' => in_array($TaskType->get('id'), range(18, 20)),
            ],
            [
                // FOS runs the SMART check of the target disk before a deploy
                // writes anything, only when it sees this argument (#2354).
                // A capture never carries it: it does not write the disk.
                'value' => 'diskcheck=' . (isset($diskcheck) ? $diskcheck : ''),
                'active' => $TaskType->isDeploy()
                    && isset($diskcheck)
                    && in_array($diskcheck, ['warn', 'block'], true),
            ],
            [
                'value' => 'bitlockerbypass=1',
                'active' => $Task->get('bypassbitlocker') > 0
            ],
            // #2419: FOS or the WinPE script (#3575) shows a target-disk menu
            // on a Deploy that sets this. Mode 2, the boot-menu Deploy Image
            // (#2640), sends multi: it asks only when several disks qualify.
            // An older FOS ignores it.
            [
                'value' => 'diskselect='
                    . (2 === (int)$Task->get('diskselect') ? 'multi' : '1'),
                'active' => $TaskType->isDeploy()
                    && $Task->get('diskselect') > 0,
            ],
            // isDeploy() first: a task that is not imaging can have no image.
            $TaskType->isDeploy() ? self::cleanBootEntriesArg($Image) : '',
            $TaskType->isDeploy() ? self::cleanOrphanedBootEntriesArg($Image) : '',
            $TaskType->isDeploy() ? self::fastStartupOffArg($Image) : '',
            // #2457, phase 4: FOS installs the approved firmware updates
            // before it deploys. A Firmware Update task never carries it. A
            // multicast host does it before it joins its session (#3147), and
            // the value mc is one an older FOS ignores: that FOS would join
            // first, and a reboot for a capsule would lock it out.
            [
                'value' => 'fwfirst=' . ($TaskType->isMulticast() ? 'mc' : '1'),
                'active' => FirmwareApproval::isFirmwareFirst($Task),
            ],
            // #3147: this Firmware Update follows a deploy, so FOS does not
            // wait 300 s for a key at its end.
            [
                'value' => 'fwafter=1',
                'active' => FirmwareApproval::isAfterDeploy($Task),
            ],
            // ADR 0023 (fos): FOS reads service/hostinfo.php for the
            // task settings only when it sees this argument. The hostless
            // path (falseTasking) builds its own array, so it never
            // carries it.
            'taskinfo=1',
            self::intermediateRebootArg(),
            $TaskType->get('kernelArgs'),
            isset($kargs) ? $kargs : '',
            self::$Host->get('kernelArgs'),
        ];
        $args = array_merge($args, $archiveArgs, $managedArgs);
        if ($TaskType->isCapture() && $Image instanceof Image && $Image->detectsOS()) {
            // Neither the kernel nor an older FOS should assemble RAID before
            // a capture that needs to identify its physical source.
            array_push($args, 'fogcaptureauto=1', 'raid=noautodetect', 'mdraid=false');
        }
        return $args;
    }

    /**
     * The same Boot Setting applies to menu boots and to FOS tasks.
     */
    protected static function intermediateRebootArg(): string
    {
        return '1' === self::getSetting('FOG_REGISTRATION_SB_CONFIRM_REBOOT')
            ? 'confirmreboot=1'
            : '';
    }

    /**
     * A free text as one word of the kernel line.
     *
     * iPXE splits its line on spaces, and FOS evals each word of
     * /proc/cmdline in bash. So a value with a character outside the plain
     * ones becomes $'...' with \xNN codes: one word, with no syntax of either,
     * and bash gives the original value back. Nothing is removed, because a
     * shorter account name can be the name of another account.
     *
     * @param mixed $value the text
     *
     * @return string
     */
    public static function kernelWord($value)
    {
        $value = (string)$value;
        $special = '/[^A-Za-z0-9._@\x80-\xFF-]/';
        if (!preg_match($special, $value)) {
            return $value;
        }
        return "$'" . preg_replace_callback(
            $special,
            static function ($match) {
                return sprintf('\\x%02x', ord($match[0]));
            },
            $value
        ) . "'";
    }

    /**
     * The code of an image type or a partition type, for the kernel line. The
     * API can write any text in these columns.
     *
     * @param mixed $value the code, such as mps
     *
     * @return string
     */
    protected static function typeCode($value)
    {
        return (string)preg_replace('/[^A-Za-z0-9_-]/', '', (string)$value);
    }

    /**
     * Remove the content variables from a kernel argument string.
     *
     * fogcontenturl, fogcontentpin, fogcontenttoken and fogcontentmanifest
     * reach FOS only in the service/hostinfo.php reply (ADR 0046, fos
     * ADR-0023). Every kernel token in FOG_KERNEL_ARGS, the host's kernel
     * arguments or the task type's arguments that holds "fogcontent", once
     * every character but a letter or digit is removed, is dropped whole.
     * That also drops a token that only mentions the prefix, such as
     * url=http://h/fogcontent/x; no real kernel argument does.
     *
     * @param mixed $args a kernel argument string
     *
     * @return string the string without those tokens
     */
    public static function stripContentArgs($args)
    {
        $args = (string)$args;
        $out = '';
        $len = strlen($args);
        $i = 0;
        while ($i < $len) {
            // Keep the whitespace between tokens as it was.
            if (ctype_space($args[$i])) {
                $out .= $args[$i++];
                continue;
            }
            // Split one token the way the kernel's next_arg() does: a double
            // quote toggles quoting anywhere in the token, and only unquoted
            // whitespace ends it, so "a"fogcontenturl=x is one token.
            $start = $i;
            $quoted = false;
            while ($i < $len && ($quoted || !ctype_space($args[$i]))) {
                if ($args[$i] === '"') {
                    $quoted = !$quoted;
                }
                $i++;
            }
            $token = substr($args, $start, $i - $start);
            // FOS also reads its variables with a shell loop that evals each
            // word of /proc/cmdline. eval removes quotes and backslashes,
            // expands ${x} and $(), honors +=, and runs ; and && as
            // separators, so "fogcontenturl"=x, fogcontent''url+=x and
            // a;fogcontenturl=x all set the variable. A token is dropped
            // when it holds the content prefix once every character but a
            // letter or digit is gone. That catches plain, quoted and
            // separator forms. It is not a boundary: a name built by shell
            // syntax (fog${a:-content}url, $'\146ogcontenturl',
            // {fogcon,x}tenturl) gets past any text filter, and whoever
            // writes kernel arguments already runs commands in FOS through
            // that eval. So FOS must take these variables only from the
            // hostinfo.php reply, and clear any kernel-line value.
            $letters = preg_replace('/[^a-z0-9]/i', '', $token);
            if (false === stripos((string)$letters, ContentToken::PREFIX)) {
                $out .= $token;
            }
        }
        return $out;
    }

    /**
     * Flatten an argument set from taskKernelArgs() into one kernel command
     * line. Public because service/hostinfo.php flattens the same set, so its
     * reply follows the same de-duplication and debug rewrite.
     *
     * An entry is either a plain string that is always included, or a
     * ['value' => ..., 'active' => ...] pair that is included only when
     * active. Both then get the same debug rewrite, which is why the two
     * branches this replaces were identical apart from where the string came
     * from.
     *
     * By value, not by reference: an earlier loop took &$arg over a (array)
     * cast and unset() the reference inside the body, which does nothing
     * useful here and is a trap the moment anyone writes through it -- the
     * cast produces a temporary, so the write lands nowhere.
     *
     * This is arithmetic on FOG's own arguments, not syntax belonging to any
     * one bootloader, so it lives here rather than being copied into each
     * renderer -- a second copy is a second place for the debug rewrite or
     * the de-duplication to drift.
     *
     * @param array $kernelArgsArray the argument set to flatten
     *
     * @return string
     */
    public static function flattenKernelArgs($kernelArgsArray)
    {
        $kernelArgs = [];
        foreach ((array)$kernelArgsArray as $arg) {
            if (is_array($arg)) {
                if (empty($arg['value']) || empty($arg['active'])) {
                    continue;
                }
                $arg = $arg['value'];
            }
            if (empty($arg)) {
                continue;
            }
            $kernelArgs[] = preg_replace(
                '#mode=debug|mode=onlydebug#i',
                'isdebug=yes',
                self::stripContentArgs($arg)
            );
        }

        return implode(
            ' ',
            array_values(
                array_unique(
                    array_filter($kernelArgs)
                )
            )
        );
    }

    /**
     * The node pinned on an archived task, read again from the database by
     * the task's node ID, and its group (#3332).
     *
     * @param \FOG\Items\Task $Task The archived task.
     *
     * @return array{0: StorageNode, 1: mixed} The node and its group.
     */
    private static function _pinnedArchiveNode($Task): array
    {
        $StorageNode = new StorageNode($Task->get('storagenodeID'));
        return [$StorageNode, $StorageNode->getStorageGroup()];
    }

    /**
     * The node that sends an archived multicast session, and its group
     * (#3129).
     *
     * @param \FOG\Items\MulticastSession $Session The archived session.
     *
     * @throws DeployRefused when the session has no usable sender
     *
     * @return array{0: StorageNode, 1: StorageGroup} The node and its group.
     */
    private static function _archiveSender($Session): array
    {
        $StorageNode = $Session->siteNode();
        if (null === $StorageNode) {
            throw new DeployRefused(_('Archived deployment source is unavailable on the multicast sender'));
        }
        return [$StorageNode, new StorageGroup($Session->get('storagegroupID'))];
    }

    /**
     * Whether a WIM deploy that Require Verified refused waits instead
     * (#3323): one of the nodes has an open verification request for the
     * image's current generation. Any other refusal keeps its text, and a
     * failed read keeps the refusal.
     *
     * @param object $Image   The image the task deploys.
     * @param array  $nodeIDs The nodes the refusal was about.
     *
     * @return bool
     */
    private static function _wimVerificationPending($Image, array $nodeIDs): bool
    {
        try {
            $rows = ContentToken::defaultIo()['rows'];
            foreach ($nodeIDs as $nodeID) {
                if (ImageVerificationManager::hasOpenRequestForCopy(
                    (int)$Image->get('id'),
                    (int)$nodeID,
                    (int)$Image->get('generation'),
                    $rows
                )) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    /**
     * Saves the node and the group a boot request chose for a task.
     *
     * @param \FOG\Items\Task $Task The task, with its new node set.
     *
     * @return bool Whether the main server stored the assignment
     */
    protected static function _saveTaskNode($Task)
    {
        // A storage node writes nothing (#2988, ADR 0062). It asks the main
        // server to bind the task to the node it chose; the main server
        // derives the group from that node, and refuses a node that is not
        // this key's or not enabled in a group of the task's image. The
        // object keeps the chosen node, so the kernel line below is the
        // same either way.
        if (!NodeWrites::route(
            [
                'op' => 'taskBind',
                'task' => (int)$Task->get('id'),
                'node' => (int)$Task->get('storagenodeID'),
            ],
            $result
        )) {
            return NodeWrites::accepted($result);
        }
        return (bool)$Task->save();
    }
    /**
     * The extraargs the chain arrived with, '' when there were none.
     *
     * Not every chain back into a flow carries them, and passing an unset
     * key to stripos()/preg_match() emits a PHP warning straight into the
     * iPXE script this class is building.
     *
     * @return string
     */
    protected static function _extraArgs()
    {
        return (string)self::requestParam('extraargs', '');
    }

    /**
     * Whether a kernel-argument string asks for a shutdown when the task
     * ends.
     *
     * stripos()'s arguments were the wrong way round at all five call sites
     * this replaces: stripos('shutdown=1', $args) searches for the
     * ARGUMENTS inside the literal, not the other way about. Two silent
     * consequences, in opposite directions.
     *
     * A real 'shutdown=1 mode=debug' was never detected -- the ten-character
     * literal cannot contain it -- so a custom iPXE menu entry that asks for
     * a shutdown never produced one. Only an extraargs of EXACTLY
     * 'shutdown=1' worked, by accident.
     *
     * And an empty string matches at offset 0, so the
     * `false !== stripos(...)` spelling reported a shutdown for any task
     * type with no kernel arguments at all. The four stock task types with
     * empty ttKernelArgs are all routed elsewhere before reaching that
     * test, which is why this has not been visible; a site-added task type,
     * or a chain posting an empty extraargs, reaches it.
     *
     * @param string $args the argument string to test
     *
     * @return bool
     */
    protected static function _wantsShutdown($args)
    {
        $args = trim((string)$args);

        return '' !== $args && false !== stripos($args, 'shutdown=1');
    }

    /**
     * Whether a source other than the task's own flag asks for a shutdown
     * (#2286), so the kernel line carries shutdownforced=1.
     *
     * FOS follows the server's task flag for the end-of-task power state,
     * unless the line is forced. The task flag can change while the task
     * runs. These sources are fixed at boot: the task type's kernel
     * arguments, the chain's extraargs, FOG_KERNEL_ARGS and the host's
     * kernel arguments. Each caller passes the sources its own kernel line
     * carries. Both lines carry the host's arguments when the host is valid:
     * taskKernelArgs() appends them, and the iPXE kernel line adds them for
     * falseTasking() (a pending host). A hostless boot passes ''.
     *
     * @param string $taskTypeArgs the task type's kernel arguments
     * @param string $extraArgs    the extraargs the chain arrived with
     * @param string $kargs        the FOG_KERNEL_ARGS setting
     * @param string $hostArgs     the host's kernel arguments, or ''
     *
     * @return bool
     */
    protected static function _shutdownForced(
        $taskTypeArgs,
        $extraArgs,
        $kargs,
        $hostArgs
    ) {
        return self::_wantsShutdown($taskTypeArgs)
            || self::_wantsShutdown($extraArgs)
            || self::_wantsShutdown($kargs)
            || self::_wantsShutdown($hostArgs);
    }
}
