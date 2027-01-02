<?php
/**
 * Hostinfo returns the host information
 *
 * PHP version 7.4+
 *
 * @category Hostinfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Agent\DirectoryJoin;
use FOG\Agent\MachineIdentity;
use FOG\Base\FOGCore;
use FOG\Boot\BootMenuBase;
use FOG\Boot\ClientCapture;
use FOG\Boot\WinpeConfig;
use FOG\Exception\DeployRefused;
use FOG\Items\MulticastSession;
use FOG\Items\Task;
use FOG\Net\ContentToken;
use FOG\Net\FirmwareCache;
use FOG\Net\ReportToken;
use FOG\Net\TaskBootArm;
use FOG\Net\UploadToken;
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareCompliance;
use FOG\Util\FirmwareObservation;
use FOG\Router\Route;
use FOG\TaskHandling\TaskingElement;
use FOG\Util\DebugSshKeys;
use FOG\Util\ArchiveUnicast;
use FOG\Util\DeployPolicy;
use FOG\Util\ImagingEngine;
use FOG\Util\WimEdition;

/**
 * Hostinfo returns the host information
 *
 * @category Hostinfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';
header('Content-Type: text/plain');
try {
    // The same host that status/hostgetkey.php gave the key of (#4645).
    MachineIdentity::fosHost();
    // This request already holds the report token of its boot. Without a taskid
    // the token names the task, or the first task by name would be refused for
    // it. It proves nothing here: withAdmission() below checks it.
    if ('1' === (string)FOGCore::requestParam('firmwarecontent', '')) {
        ReportToken::selectTaskForPost(FOGCore::$Host);
    }
    $Task = FOGCore::$Host->get('task');
    //if (FOGCore::$useragent) {
    //    throw new Exception(_('Cannot view from browser'));
    //}
    // Before the token is read: a temporary maintenance host has its variables
    // on the kernel line and gets nothing here for its MAC (#3146).
    if (FOGCore::$Host->isMaintenanceOnly() || !$Task->isValid()) {
        throw new \Exception(_('Invalid tasking!'));
    }
    $hosttoken = filter_input(INPUT_POST, 'hosttoken');
    if (!$hosttoken) {
        $hosttoken = filter_input(INPUT_GET, 'hosttoken');
    }
    if (!$hosttoken) {
        throw new \Exception(_('No token passed to authenticate this host'));
    }
    if (!FOGCore::$Host->get('tokenlock')) {
        throw new \Exception(_('Have not locked the host for access'));
    }
    // A token is good for HOST_TOKEN_TTL seconds from the time it was issued.
    if (time() - (int)FOGCore::$Host->get('tokenlocktime') >= FOGCore::HOST_TOKEN_TTL) {
        throw new \Exception(_('Invalid token passed for host'));
    }
    // The stored value is the sha256 of the token. A constant-time compare:
    // a loose != also equates numeric strings.
    $tokenHash = hash('sha256', (string)$hosttoken);
    if (!hash_equals((string)FOGCore::$Host->get('token'), $tokenHash)) {
        throw new \Exception(_('Invalid token passed for host'));
    }
    /*
     * Consume the token now, before the reply is built, so a reply that then
     * throws still leaves no usable token. Raw SQL, not HostManager::update():
     * the manager cannot report affected rows. Two requests with the same
     * token cannot both change the row, so only one gets a reply.
     */
    global $DB;
    $consumedToken = FOGCore::createSecToken();
    $DB->query(
        'UPDATE `hosts` SET `hostInfoKey`=:new,`hostInfoLock`=0,'
        . '`hostInfoLockTime`=0 '
        . 'WHERE `hostID`=:id AND `hostInfoKey`=:hash AND `hostInfoLock`=1',
        [],
        [
            ':new' => $consumedToken,
            ':id' => FOGCore::$Host->get('id'),
            ':hash' => $tokenHash
        ]
    );
    if ($DB->affectedRows() !== 1) {
        throw new \Exception(_('Invalid token passed for host'));
    }
    // The raw UPDATE left the loaded host holding the used token and its
    // lock. A listener that saves this object (HOST_INFO_EXPOSE, or the clone
    // BOOT_ITEM_NEW_SETTINGS gets) would write them back and revive the
    // token, so the object takes the consumed values before anything shares it.
    FOGCore::$Host
        ->set('token', $consumedToken)
        ->set('tokenlock', false)
        ->set('tokenlocktime', 0);
    // FOS names its task when it asks again during the task: the host can have
    // two active tasks (#4587). After the token, so that only the host itself
    // gets an answer, and a refusal leaves no locked token behind.
    $Task = TaskingElement::namedTask($Task);
    if (null === $Task) {
        throw new \Exception(_('The task this machine started is no longer active.'));
    }
    // $Task was loaded above with its own Host built from the old row. A hook
    // reaches that copy through $Host->get('task')->getHost() and through a
    // clone of the task, so the task takes this host object too.
    $Task->set('host', FOGCore::$Host);
    $TaskType = $Task->getTaskType();
    $Image = $Task->getImage();
    // FOS or the FOG WinPE script (#3029). A WIM task gets its reply, and
    // so its tokens, only for the WinPE runner; a Partclone task only for
    // FOS. A refusal comes before any token is minted.
    $runner = ImagingEngine::RUNNER_FOS;
    $archived = ArchiveUnicast::selected($Task);
    $archive = null;
    if ($TaskType->isImagingTask() || $TaskType->isMulticast()) {
        $runner = ImagingEngine::runnerFromRequest();
        if ($archived) {
            ArchiveUnicast::assertRunner($runner);
        } elseif (!$TaskType->isMulticast()) {
            ImagingEngine::assertAllowed($Image, false, $runner, (bool)$TaskType->isCapture());
            // The file of a task of an edition can change after the task was
            // made (#3571).
            $reason = WimEdition::taskRefusal($Task, $Image);
            if ('' !== $reason) {
                throw new DeployRefused($reason);
            }
        }
    }
    if ($TaskType->isCapture() && $Image->detectsOS()
        && '1' !== (string)FOGCore::requestParam('captureos', '')
    ) {
        throw new \RuntimeException(_('Choose an operating system on the image or use a compatible FOS build.'));
    }
    // The image that a person sees for this task: the edition (#3571).
    // Everything else in this reply is for the file.
    $ShownImage = WimEdition::isTask($Task) ? WimEdition::shownImage($Task) : null;
    if ($TaskType->isInitNeededTasking()) {
        if ($TaskType->isMulticast()) {
            $ids = Route::getList(
                'multicastsessionassociation',
                ['taskID' => $Task->get('id')]
            );
            $msIDs = [];
            foreach ($ids as $id) {
                $msIDs[] = $id->msID;
            }

            $MulticastSession = new MulticastSession(FOGCore::maxId($msIDs));
            if (!$MulticastSession->isValid()) {
                // With no session there is no archived snapshot to apply.
                ImagingEngine::assertAllowed($Image, true, $runner);
                throw new \Exception(_('Invalid Multicast Session'));
            }
            // The same image the boot menu names: the stream's. The helper
            // only sets the values, so save the task when the image changed.
            $archiveMulticast = null !== $MulticastSession->archiveGeneration();
            if ($archiveMulticast) {
                ArchiveUnicast::assertRunner($runner);
                // With the task, a client that is finishing after the session
                // completed is still answered.
                $archive = $MulticastSession->archivedSource(null, (int)$Task->get('id'));
            } else {
                ImagingEngine::assertAllowed($Image, true, $runner);
            }
            $TaskImage = $Image;
            $Image = BootMenuBase::reconcileMulticastImage(
                $Task,
                $MulticastSession,
                $Image
            );
            if (!$archiveMulticast) {
                ImagingEngine::assertAllowed($Image, true, $runner);
            }
            if ($Image !== $TaskImage) {
                $Task->save();
            }
        }
        $StorageGroup = $StorageNode = null;
        $localWinpe = false;
        /*
         * FOS sends taskinfo=1 only when its kernel line came from the boot
         * menu's getTasking(). That boot already chose the node (plugin hook,
         * overflow move) and recorded it on the task, so use it: the hook and
         * the group's current optimal node could pick another, and a value
         * here overrides the kernel line in FOS. No server state tells the two
         * boots apart, because task creation records a node too. A task made
         * by registration has not been through getTasking(), so the hook
         * still chooses its node (#2188).
         */
        $RecordedNode = $Task->getStorageNode();
        if ($archived) {
            $archive = ArchiveUnicast::forTask($Task, $RecordedNode, true);
            $StorageNode = $RecordedNode;
        } elseif (!$archived
            && ImagingEngine::RUNNER_WINPE === $runner
            && $TaskType->isImagingTask()
            && !$TaskType->isMulticast()
            && ImagingEngine::WIM === $Image->get('engine')
            && '1' !== (string)FOGCore::requestParam('taskinfo', '')
        ) {
            /*
             * A locally staged WinPE (#3388): no boot menu chose a node, so
             * choose and bind it here as getTasking() does. A refusal comes
             * before any token is minted and leaves the task as it was. The
             * menu's tests come first: the media was staged earlier, so the
             * image, the task or the MAC can have changed since.
             * An archived task never comes here: only FOS runs one (#3332).
             */
            $reason = FOGCore::$Host->get('mac')->isImageIgnored()
                ? _('This MAC is set to be ignored for imaging.')
                : ImagingEngine::hostTaskRefusal(
                    $Task,
                    $TaskType,
                    $Image,
                    FOGCore::$Host
                );
            if ('' !== $reason) {
                throw new \Exception($reason);
            }
            list($StorageGroup, $StorageNode) = BootMenuBase::chooseTaskNode(
                FOGCore::$Host,
                $Task,
                $TaskType,
                $Image,
                null,
                (string)FOGCore::$remoteaddr,
                false,
                false
            );
            // The web address and pin the agent wrote to its fog.ini.
            $config = WinpeConfig::values(WinpeConfig::requestWeb());
            $reason = BootMenuBase::bindWinpeNode(
                $Task,
                $TaskType,
                $Image,
                $StorageGroup,
                $StorageNode,
                (string)($config['web'] ?? ''),
                (string)($config['pin'] ?? '')
            );
            if ('' !== $reason) {
                throw new \Exception($reason);
            }
            $localWinpe = true;
        } elseif ((int)$Task->get('capturePathID') > 0) {
            $StorageNode = $Task->pinnedCaptureNode();
            $StorageGroup = $Task->getStorageGroup();
        } elseif ('1' === (string)FOGCore::requestParam('taskinfo', '')
            && $RecordedNode
            && $RecordedNode->isValid()
        ) {
            $StorageNode = $RecordedNode;
        } else {
            $HookManager->processEvent(
                'BOOT_TASK_NEW_SETTINGS',
                [
                    'Host' => &FOGCore::$Host,
                    'StorageNode' => &$StorageNode,
                    'StorageGroup' => &$StorageGroup
                ]
            );
            /*
             * The boot menu never chose a node for a task that registration
             * made, so the client's network scope must choose it here. Without
             * this, a scoped client that registers and deploys at once images
             * from the load-based node. The rule is getTasking()'s: a plugin's
             * node wins, and only a unicast deploy takes a site node.
             * Recording it on the task makes check-in count the node FOS
             * mounts.
             */
            if (!$StorageNode || !$StorageNode->isValid()) {
                $scopeHit = BootMenuBase::scopeNodeFor(
                    $Task,
                    $TaskType,
                    $Image,
                    (string)FOGCore::$remoteaddr,
                    FOGCore::$Host
                );
                if ($scopeHit) {
                    list($StorageGroup, $StorageNode) = $scopeHit;
                    $changed = false;
                    if ($Task->get('storagenodeID') != $StorageNode->get('id')) {
                        $Task->set('storagenodeID', $StorageNode->get('id'));
                        $changed = true;
                    }
                    if ($Task->get('storagegroupID') != $StorageGroup->get('id')) {
                        $Task->set('storagegroupID', $StorageGroup->get('id'));
                        $changed = true;
                    }
                    if ($changed) {
                        $Task->save();
                    }
                }
            }
        }
        if (!$StorageGroup || !$StorageGroup->isValid()) {
            $StorageGroup = $Image->getStorageGroup();
        }
        // The image a deploy reads, for the deploy policy (#2429). Null for
        // a capture and for a task that images nothing.
        $deployImageID = DeployPolicy::deployImageID(
            $TaskType->isImagingTask(),
            $Task,
            $TaskType,
            $Image
        );
        // The node the task was queued against, so FOS mounts the node the
        // boot menu counted this task on, not whichever one is optimal now.
        if (!$StorageNode || !$StorageNode->isValid()) {
            $StorageNode = (
                $RecordedNode && $RecordedNode->isValid() ?
                $RecordedNode :
                $StorageGroup->getOptimalStorageNode($deployImageID)
            );
        }
        // A session a site node sends (#2892): that node is the one FOS
        // mounts, whatever the recorded node or the hook said.
        if (isset($MulticastSession)) {
            $SiteNode = $MulticastSession->siteNode();
            if ($SiteNode) {
                $StorageNode = $SiteNode;
            }
        }
        $osid = $Image->get('osID');
        $img = $Image->get('path');
        // The hand-off (#2429): FOS takes this node from the reply, and a
        // value here overrides its kernel line. A refusal reaches FOS as the
        // text this file's catch block prints, with exit status 1.
        if (null === $archive && null !== $deployImageID) {
            DeployPolicy::assertNodeVerified(
                $Image,
                $StorageNode,
                $TaskType->isMulticast()
            );
        }
    }
    $sameBoot = true;
    foreach ([
        FOGCore::$Host->get('kernel'),
        FOGCore::$Host->get('init'),
        FOGCore::$Host->get('kernelArgs'),
        $TaskType->get('kernel'),
        $TaskType->get('initrd')
    ] as $override) {
        if ('' !== trim((string)$override)) {
            $sameBoot = false;
        }
    }
    /*
     * A plugin on BOOT_ITEM_NEW_SETTINGS can change how a registered host
     * boots. This used to set samebootok=0 whenever any plugin listened, so
     * the Location plugin alone sent every host back through a reboot.
     *
     * The FOS asking here booted as an unregistered host, and the boot menu
     * runs the hook only for a registered one (IpxeBootMenu), so this boot
     * had the defaults. Dry-run the hook on those defaults and compare only
     * what FOS gets from it: the kernel and init file names, and the
     * loglevel, ramdisk size and keymap arguments.
     *
     * The same file name from another server is the same boot: the kernel
     * and init are already loaded, and that is all Location's TFTP option
     * changes. 'webserver' is not compared either: it is iPXE's boot-url, and
     * IpxeBootMenu builds FOS's web= before the hook runs.
     *
     * The hook gets a clone of the host, so no plugin can change the host
     * this reply is built from. A plugin that saves the host still writes
     * the row: SubnetGroup sets group membership here, as the PXE boot that
     * this replaces would have done.
     *
     * The defaults are the x86_64 settings. A plugin sees the same value
     * before and after, so the arch matters only to a plugin that chooses by
     * the input file name, and none does.
     */
    if ($sameBoot && $HookManager->listenerCount('BOOT_ITEM_NEW_SETTINGS') > 0) {
        list($kernel, $init, $loglevel, $ramsize, $keymap, $memtest, $webserver, $webroot)
            = FOGCore::getSetting([
                'FOG_TFTP_PXE_KERNEL',
                'FOG_PXE_BOOT_IMAGE',
                'FOG_KERNEL_LOGLEVEL',
                'FOG_KERNEL_RAMDISK_SIZE',
                'FOG_KEYMAP',
                'FOG_MEMTEST_KERNEL',
                'FOG_WEB_HOST',
                'FOG_WEB_ROOT',
            ]);
        // The keys IpxeBootMenu passes. memtest through keySequence are not
        // compared: they are here because a plugin reads and rewrites them.
        $before = [
            'bzImage' => $kernel,
            'imagefile' => $init,
            'initrd' => $init,
            'loglevel' => $loglevel,
            'ramsize' => $ramsize,
            'keymap' => $keymap,
            'memtest' => $memtest,
            'memdisk' => 'memdisk',
            'webserver' => $webserver,
            'webroot' => trim((string)$webroot, '/'),
            'timeout' => 0,
            'keySequence' => '',
        ];
        $after = $before;
        // clone is shallow: the loaded task would stay shared, and the reply
        // reads isDebug and bypassbitlocker from it after the hook.
        $dryHost = clone FOGCore::$Host;
        $dryHost->set('task', clone $Task);
        // The boot menu passes the master node and its group. They are not
        // compared, and a hook that needs them for a choice reads its own.
        $dryGroup = $dryNode = null;
        $dryArgs = [
            'Host' => &$dryHost,
            'StorageGroup' => &$dryGroup,
            'StorageNode' => &$dryNode,
        ];
        foreach (array_keys($after) as $key) {
            $dryArgs[$key] = &$after[$key];
        }
        $HookManager->processEvent('BOOT_ITEM_NEW_SETTINGS', $dryArgs);
        unset($dryArgs);
        // IpxeBootMenu boots 'initrd' when a plugin changed it, else 'imagefile'.
        $afterInit = $after['initrd'] !== $before['initrd']
            ? $after['initrd']
            : $after['imagefile'];
        if (basename((string)$after['bzImage']) !== basename((string)$before['bzImage'])
            || basename((string)$afterInit) !== basename((string)$before['imagefile'])
            // The boot menu reads the host's kernel arguments after the hook.
            || '' !== trim((string)$dryHost->get('kernelArgs'))
        ) {
            $sameBoot = false;
        }
        foreach (['loglevel', 'ramsize', 'keymap'] as $key) {
            if ((string)$after[$key] !== (string)$before[$key]) {
                $sameBoot = false;
            }
        }
    }
    $Inventory = FOGCore::$Host
        ->get('inventory');
    $MACs = FOGCore::$Host
        ->getMyMacs();
    $clientMacs = array_filter(
        (array)FOGCore::parseMacList(
            implode('|', (array)$MACs),
            false,
            true
        )
    );
    // The join account goes to FOS only for a host that joins a domain.
    // With useAD off nothing on the client consumes it, so it stays here.
    $adUser = $pass = '';
    if (FOGCore::$Host->get('useAD')) {
        // One decoder for every stored shape (#2831).
        $pass = FOGCore::decodeStoredText(FOGCore::$Host->get('ADPass'));
        // The account for the host's domain, which a plugin may supply
        // (GH-1887): FOS gets the same join account the clients do.
        list($adUser, $pass) = DirectoryJoin::account(
            FOGCore::$Host,
            (string)FOGCore::$Host->get('ADUser'),
            (string)$pass
        );
    }
    $productKey = FOGCore::decodeStoredText(FOGCore::$Host->get('productKey'));
    // GHSA-666x-5fjv-v8j9: the token that opens this reply comes from an
    // unauthenticated, MAC-resolved request (status/hostgetkey.php), and FOS
    // holds no secret that could make it otherwise. So the join password and
    // the product key are sent only where the admin has declared the imaging
    // networks in FOG_HOSTKEY_ALLOWED_SOURCES, and only to a caller inside
    // them. FOS itself reads neither value; a post download script can, and
    // gets empty values until the setting is set. The empty check is made
    // here because hostKeySourceAllowed() allows every source when the
    // setting is empty, which is right for the token and wrong for these.
    $hostKeySources = trim((string)FOGCore::getSetting('FOG_HOSTKEY_ALLOWED_SOURCES'));
    if ('' === $hostKeySources
        || !FOGCore::hostKeySourceAllowed(filter_input(INPUT_SERVER, 'REMOTE_ADDR'))
    ) {
        $pass = $productKey = '';
    }
    $repFields = [
        // No task variable is set here. The boot menu's own code sends them
        // after the hook below, and only the ones the kernel line carries: FOS
        // lets a value here override the kernel line (ADR 0023).
        // '1' only when the boot already in progress equals the one this
        // task would boot: no kernel, init or argument override on the host
        // or the task type, and no plugin that rewrites the boot item.
        'samebootok' => $sameBoot ? '1' : '0',
        // Exposed other elements
        'hostdesc' => FOGCore::$Host->get('description'),
        'hostip' => FOGCore::$Host->get('ip'),
        'hostimageid' => FOGCore::$Host->get('imageID'),
        'hostbuilding' => FOGCore::$Host->get('building'),
        'hostusead' => FOGCore::$Host->get('useAD'),
        'hostaddomain' => FOGCore::$Host->get('ADDomain'),
        'hostaduser' => $adUser,
        'hostadou' => str_replace(';', '', FOGCore::$Host->get('ADOU')),
        'hostadpass' => trim($pass),
        'hostproductkey' => trim($productKey),
        'imagename' => ($ShownImage ?? $Image)->get('name'),
        'imagedesc' => ($ShownImage ?? $Image)->get('description'),
        'imageosid' => $osid,
        'imagepath' => $img,
        'primaryuser' => $Inventory->get('primaryUser'),
        'othertag' => $Inventory->get('other1'),
        'othertag1' => $Inventory->get('other2'),
        'sysman' => $Inventory->get('sysman'),
        'sysproduct' => $Inventory->get('sysproduct'),
        'sysserial' => $Inventory->get('sysserial'),
        'mbman' => $Inventory->get('mbman'),
        'mbserial' => $Inventory->get('mbserial'),
        'mbasset' => $Inventory->get('mbasset'),
        'mbproductname' => $Inventory->get('mbproductname'),
        'caseman' => $Inventory->get('caseman'),
        'caseserial' => $Inventory->get('caseserial'),
        'caseasset' => $Inventory->get('caseasset'),
    ];
    $HookManager->processEvent(
        'HOST_INFO_EXPOSE',
        [
            'repFields' => &$repFields,
            'Host'=>&FOGCore::$Host
        ]
    );
    if (null !== $archive) {
        // Post-download scripts read these fields alongside the FOS variables.
        $repFields = array_replace($repFields, ArchiveUnicast::scriptMetadata($archive, (int)$osid));
    }
    // A listener on the hook must not send a task variable that the kernel
    // line leaves out: FOS lets a reply value override the kernel line.
    foreach (BootMenuBase::TASK_KEYS as $taskKey) {
        unset($repFields[$taskKey]);
    }
    // The task variables of the kernel line (ADR 0023). The boot menu's own
    // code builds them, so this reply and the kernel line cannot drift. They
    // come after the hook, so the kernel line's order wins here too: the task
    // type, then FOG_KERNEL_ARGS, then the host's kernelArgs, last token last.
    // There is no chain request here, so extraargs is empty. A token with no =
    // is a kernel flag and is skipped. A value keeps the backslashes of
    // escapeshellcmd(), as on the kernel line: FOS reads /proc/cmdline as is.
    $taskArgs = BootMenuBase::flattenKernelArgs(
        BootMenuBase::taskKernelArgs(
            $Task,
            $TaskType,
            $Image,
            $StorageNode ?? null,
            $MulticastSession ?? null,
            '',
            $runner
        )
    );
    foreach ((array)preg_split('#\s+#', trim($taskArgs)) as $token) {
        if (false === strpos($token, '=')) {
            continue;
        }
        // Split at the first = only: the kernel line keeps the full value.
        list($name, $value) = explode('=', $token, 2);
        $repFields[$name] = $value;
    }
    // The kernel line can hold the account in a coded form, which only the
    // loop of FOS over /proc/cmdline decodes. This reply sends the name.
    $account = (string)$Task->get('passreset');
    if ('' !== $account && BootMenuBase::kernelWord($account) === ($repFields['winuser'] ?? '')) {
        $repFields['winuser'] = $account;
    }
    // The SSH public keys FOS installs for root on a debug task (#2193).
    // Last, after the hook and the kernel line's variables, and always sent,
    // empty when the task is not a debug task: FOS lets a reply value override
    // the kernel line, so only this line decides. A debugsshkeys= in the host's
    // kernelArgs, or from a listener, never reaches FOS.
    $repFields['debugsshkeys'] = DebugSshKeys::forTask(
        $Task,
        $TaskType,
        (string)FOGCore::getSetting(DebugSshKeys::SETTING)
    );
    // The content URL, the node's TLS pin and the task's read token
    // (ADR 0046, fos ADR-0023). Last, as debugsshkeys is, and always sent,
    // empty unless every condition holds: no listener and no kernel argument
    // decides them. The token goes only in this reply, never on the kernel
    // line. Minting it saves the hash of the task. FOS asks with content=1
    // only where it keeps the four out of the environment, so an older FOS
    // or a USB boot gets them empty.
    $hasFirmwareMinimums = $Task instanceof Task && FirmwareCompliance::deploymentMinimums($Task);
    $firmwareContent = $hasFirmwareMinimums && '1' === (string)FOGCore::requestParam('firmwarecontent', '');
    $currentReport = '';
    if ($firmwareContent) {
        $currentReport = ReportToken::posted();
        $contentNode = $StorageNode ?? null;
        $contentFields = FirmwareObservation::withAdmission(
            (int)$Task->get('id'),
            (int)$Task->get('hostID'),
            $currentReport,
            static function () use ($Task, $TaskType, $Image, $contentNode): array {
                return ContentToken::forTask($Task, $TaskType, $Image, $contentNode, true);
            }
        );
        if (null === $contentFields) {
            http_response_code(409);
            throw new \RuntimeException(_('This boot no longer has firmware clearance for imaging.'));
        }
    } elseif ($hasFirmwareMinimums) {
        $currentReport = FirmwareObservation::newBoot($Task, '1' === (string)FOGCore::requestParam('report', ''));
        $contentFields = array_fill_keys(ContentToken::NAMES, '');
    }
    foreach ($contentFields ?? ContentToken::forTask(
        $Task,
        $TaskType,
        $Image,
        $StorageNode ?? null,
        '1' === (string)FOGCore::requestParam('content', '')
    ) as $key => $val) {
        $repFields[$key] = $val;
    }
    // The upload token that lets a capture write to its node over HTTPS
    // (#3028). After the content values and before the report token. Always
    // sent, empty unless FOS asked with contentup=1 and the task, the node
    // and the node's staging folder allow it: no listener and no kernel
    // argument decides them. An older FOS never asks, so it gets them empty.
    // Minting it replaces the task's stored hash. A call that does not ask
    // ends no token. It only marks the task, from the same address (#4130).
    foreach (UploadToken::forTask(
        $Task,
        $TaskType,
        $StorageNode ?? null,
        '1' === (string)FOGCore::requestParam('contentup', '')
    ) as $key => $val) {
        $repFields[$key] = $val;
    }
    // The report token that the six report endpoints require (#2549). Last,
    // as the content values are, and always sent, empty unless FOS asked with
    // report=1: no listener and no kernel argument decides it. Minting it
    // replaces the task's stored hash, so an earlier boot's token stops
    // working.
    $repFields[ReportToken::FIELD] = $hasFirmwareMinimums ? $currentReport : ReportToken::forTask(
        $Task,
        '1' === (string)FOGCore::requestParam('report', '')
    );
    if ($Task->isCapture() && ImagingEngine::RUNNER_FOS === $runner
        && '1' === (string)FOGCore::requestParam('captureos', '')
        && '' !== $repFields[ReportToken::FIELD]
    ) {
        $repFields['fogcaptureos'] = 1;
        $repFields['fogcaptureauto'] = (int)$Image->detectsOS();
    }
    // A USB boot has no kernel line from the boot menu. With this, a capture
    // from the boot menu holds after an error there too, also when no report
    // token could be stored.
    if ($Task->isCapture() && ImagingEngine::RUNNER_FOS === $runner
        && ClientCapture::taskReceipt((int)$Task->get('id'))['user'] > 0
    ) {
        $repFields['clientcapture'] = (int)$Task->get('id');
    }
    // The first IP that boots a task owns its FOS secrets (#2607). A FOS that
    // asked for the report token arms the task here when no boot has armed it
    // yet: a registration that runs on into a deploy never passed
    // getTasking(), and neither did a USB boot. It is not a new boot, so it
    // never resets a release that an iPXE boot armed.
    if ('' !== $repFields[ReportToken::FIELD]) {
        TaskBootArm::arm(
            (int)$Task->get('id'),
            (string)FOGCore::$remoteaddr,
            false,
            (string)FOGCore::$Host->get('name')
        );
        // FOS posts it back before it wipes a disk, so a task that replaced
        // this one is not taken for it (#4443).
        $repFields['fogtaskid'] = (int)$Task->get('id');
    }
    // The task a locally staged WinPE got this reply for. It posts the id at
    // the check-in, so it never checks in a task that replaced this one.
    if (!empty($localWinpe)) {
        $repFields['fogtaskid'] = $Task->get('id');
    }
    // The firmware approval mode and the decision list (#2457, phase 3).
    // Last, as debugsshkeys is, and always sent, empty unless the task is a
    // Firmware Update task: no listener and no kernel argument decides them.
    foreach (FirmwareApproval::hostinfoFields($Task) as $key => $val) {
        $repFields[$key] = $val;
    }
    // The storage node FOS may fetch firmware CABs from (#2874, slice 5c).
    // Last, like fwapproval: no listener and no kernel argument decides them,
    // so a forged fwcacheurl cannot send FOS to another server. Both are
    // always sent, empty unless the task, the setting and a site node allow.
    foreach (FirmwareCache::hostinfoFields(
        $Task,
        (string)FOGCore::$remoteaddr,
        [],
        FOGCore::$Host
    ) as $key => $val) {
        $repFields[$key] = $val;
    }
    foreach ((array)$repFields as $key => $val) {
        // Not escapeshellarg(): with the C locale it drops every letter that
        // is not ASCII, and an account name is then another account.
        printf(
            "[[ -z $%s ]] && export %s='%s'\n",
            $key,
            $key,
            str_replace("'", "'\\''", (string)$val)
        );
    }
} catch (\PDOException $e) {
    echo Initiator::e(FOGCore::databaseFault('hostinfo', $e));
    exit(1);
} catch (\Exception $e) {
    echo Initiator::e($e->getMessage());
    exit(1);
}
