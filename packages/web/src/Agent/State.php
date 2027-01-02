<?php
/**
 * Desired state for an enrolled agent, and the results it reports back.
 *
 * PHP version 7.4+
 *
 * @category State
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Assign\Resolver;
use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Boot\BootMenuBase;
use FOG\Boot\WinpeConfig;
use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Items\HostFactState;
use FOG\Items\Image;
use FOG\Items\PowerManagement;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Items\WinpeMedia;
use FOG\Net\SiteBootFiles;
use FOG\Router\Route;
use FOG\Util\ArchiveUnicast;
use FOG\Util\ImagingEngine;
use FOG\Util\WinpeStore;

/**
 * The convergence half of the protocol (design 0001 section 2): the server
 * holds a desired state per host, the agent fetches it when the revision
 * moves, reconciles, and reports.
 *
 * A capability is listed for a host when its legacy module is on for that
 * host -- the global FOG_CLIENT_*_ENABLED setting and the host's resolved
 * module set, exactly the two checks FOGClient makes for the old client --
 * so an admin's existing per-host and per-group module choices carry over
 * unchanged. Desired state is built only for the capabilities listed, and
 * the revision is a digest of that state, so "anything changed?" costs the
 * poll one string compare.
 *
 * Results are audit rows for now (renderable, on the host): the place FOG
 * already shows what happened to a host, and no schema until inventory
 * needs one.
 *
 * @category State
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class State extends FOGBase
{
    /**
     * Capability name => the legacy module short name that switches it.
     */
    const CAPABILITIES = [
        'hostname' => 'hostnamechanger',
        'taskreboot' => 'taskreboot',
        // The agent runs capabilities in this order, so software comes
        // before snapin: packages are installed before any snapin runs. A
        // Sysprep snapin must not run before its software (forum 18322).
        // Certificates come before both: a package source behind the CA
        // then works in the same pass (#4440).
        'certificates' => 'certificates',
        'software' => 'software',
        'snapin' => 'snapinclient',
        'power' => 'powermanagement',
        // The one legacy client module the rebuild keeps rather than
        // drops (design 0014). Same switch, same per-host time, same
        // five-minute floor an admin already knows.
        'autologout' => 'autologout',
        // Both halves of the hostnamechanger module, kept apart on the wire
        // because they are different acts with different blast radii: a
        // rename touches this machine, a domain join touches somebody's
        // directory and carries a credential. An admin who has turned the
        // module off has turned off both, which is what they meant.
        'directory' => 'hostnamechanger',
        // Gated on the EXISTING printermanager module, not a new switch:
        // admins have been turning that one off for a decade and know
        // where it is, so a host's current choice carries over untouched
        // (design 0010 section 5).
        'printers' => 'printermanager',
        // Gated on the EXISTING powermanagement module, for the printers
        // reason: that is the switch an admin already turns off to stop
        // FOG touching a machine's power, and relaying a wake is FOG using
        // this machine to touch another one's (design 0011 section 4).
        'wake' => 'powermanagement',
        // The legacy client activated Windows from inside HostnameChanger
        // too, so the same switch keeps meaning the same thing (design
        // 0016). A key is a license, not a directory credential, so it
        // travels in its own block.
        'activation' => 'hostnamechanger'
    ];

    /**
     * Results the agent reports that are not a capability of their own:
     * the reboot coordinator's decisions (design 0001 section 6).
     */
    const RESULT_SOURCES = ['reboot', 'update'];

    /**
     * Capabilities whose reports can address one server-owned row: the
     * class's report(Host, id, body) keeps the row, reads the exit code
     * against its return-code table and answers the outcome the agent
     * acts on.
     *
     * @var array<string, class-string>
     */
    const ITEM_REPORTS = [
        'snapin' => Snapins::class,
        'software' => SoftwareSet::class,
        'printers' => PrinterSet::class,
        'certificates' => CertificateSet::class,
        // The row here is the host's own membership, and the agent
        // addresses it by the only id it knows: its host id. Deliberately
        // an ITEM report and not a shape of its own -- the outer `status`
        // is the capability's applied/failed, and a join has its own
        // vocabulary (joined, refused, unsupported) that needs somewhere to
        // live that is not that field.
        'directory' => DirectoryJoin::class,
        // The row here is another host's pending wake, which is the only
        // item report whose id is NOT the reporting host's own. What makes
        // that safe is the pending row itself: a host may only report on a
        // wake it was actually asked to send, so there is no id it can
        // name that it was not already handed.
        'wake' => WakeRelay::class,
    ];

    /**
     * Capabilities with bytes to fetch for one row: the class's
     * payload(Host, id) checks the row is the host's own and streams it.
     *
     * @var array<string, class-string>
     */
    const PAYLOADS = [
        'snapin' => Snapins::class,
        // A release file from this server's cache (schema 438). The id is
        // an agentReleaseArtifacts row; payload() serves only the file for
        // the version the host is told to run.
        'update' => Update::class,
        // The snapins of a host's own snapin software entries (#2793). The
        // id is a snapin id; SoftwareSet::payloadSnapin() decides.
        'software' => SoftwareSet::class,
    ];

    /**
     * What the agent may report for one capability.
     *
     * `pending` is work that waits on something outside the agent, such as
     * a rename held by the join cooldown (design 0017). Nothing failed, so
     * it is not `failed`.
     */
    const RESULT_STATUSES = [
        'applied', 'unchanged', 'pending_reboot', 'pending', 'failed'
    ];

    /**
     * Fact kinds an agent reports about its own host => the class that
     * stores one (design 0006). Facts ride the poll request, not `result`:
     * they are what the host observed, not what it did with a task.
     *
     * A third kind is an entry here and a block in the poll, never a new
     * route -- the route rule (protocol-v1.md).
     *
     * @var array<string, class-string>
     */
    const FACT_REPORTS = [
        'inventory' => InventoryFacts::class,
        'software' => SoftwareFacts::class,
        'directory' => DirectoryFacts::class,
        'printers' => PrinterFacts::class,
        'network' => NetworkFacts::class,
        // The second reporter for hosts.hostSbState (design 0012). iPXE
        // writes the same column on every netboot; this one speaks on
        // every poll, which is what a machine that boots its own disk
        // actually does. Both go through
        // SecureBootState::fromBootRequest() so there is one mapping.
        'secureboot' => SecureBootFacts::class,
    ];

    /**
     * Fact kinds whose stored hash is kept per seat OS.
     *
     * Only software: its list is one OS's programs, so two seats of a
     * dual-boot host would keep invalidating one shared hash. Inventory,
     * secureboot and the rest describe the one machine, so they stay one
     * hash per host.
     *
     * @var array<int, string>
     */
    const PER_OS_FACTS = ['software'];

    /**
     * The files wimboot injects on the PXE path, relative to the FOG web
     * root (#3388). The web server serves both as static files.
     *
     * @var array<string, string>
     */
    const WINPE_SCRIPTS = [
        'script' => 'service/winpe/fogwinpe.ps1',
        'shell' => 'service/winpe/winpeshl.ini'
    ];

    /**
     * A test replaces the web root that holds WINPE_SCRIPTS with this.
     *
     * @var string|null
     */
    private static $_winpeRoot = null;

    /**
     * Replaces the web root that holds WINPE_SCRIPTS. For tests.
     *
     * @param string|null $root the root with its trailing slash, or null to
     *                          restore the default
     *
     * @return void
     */
    public static function useWinpeRoot(?string $root): void
    {
        self::$_winpeRoot = $root;
    }

    /**
     * The setting that gates fact collection for the whole install.
     */
    const FACTS_SETTING = 'FOG_AGENT_INVENTORY_ENABLED';

    /**
     * FOG's existing module for user tracking (design 0008). Admins have
     * been switching this off for a decade, so sessions honor it rather
     * than inventing a second switch nobody knows to look at.
     */
    const SESSIONS_MODULE = 'usertracker';

    /**
     * The capabilities this server offers this host.
     *
     * @param Host $Host the principal
     *
     * @return array capability names, in CAPABILITIES order
     */
    public static function capabilities(Host $Host)
    {
        $global = self::getGlobalModuleStatus();
        $on = (array)Route::getIds(
            'module',
            ['id' => $Host->resolvedModules()],
            'shortName'
        );
        $out = [];
        foreach (self::CAPABILITIES as $capability => $shortName) {
            if (!empty($global[$shortName]) && in_array($shortName, $on, true)) {
                $out[] = $capability;
            }
        }
        // Self-update has no legacy module to be gated on -- the old
        // client's updater was a different thing and design 0015 does not
        // reproduce it -- so it is gated on an admin having named a
        // version. Empty is the shipped default, so no host begins
        // updating itself because somebody upgraded their server, which is
        // the rule 0010 and 0011 already hold themselves to.
        if ('' !== Update::version($Host)) {
            $out[] = Update::CAPABILITY;
        }
        return $out;
    }

    /**
     * The activation block (design 0016), or null when there is nothing
     * to install.
     *
     * The key is sent only when it decodes to a valid key and the host
     * enrolled as Windows. Legacy rows may be AES or base64 encoded, and
     * decodeStored() is the one decoder for these legacy fields.
     *
     * @param Host $Host the principal
     *
     * @return array|null
     */
    private static function _activation(Host $Host)
    {
        $key = DirectoryPlacement::decodeStored($Host->get('productKey'));
        if (!self::productKeyIsValid($key)) {
            return null;
        }
        // Only the Windows seat gets the key. A Linux seat on the same host
        // is told nothing.
        if (!Seat::isWindows($Host)) {
            return null;
        }
        return ['key' => self::productKeyFormat($key)];
    }
    /**
     * The WinPE media of the task block (#3388), or null when the agent has
     * nothing to stage.
     *
     * The agent stages these files on the local disk to boot WinPE without
     * PXE, and trusts the hashes, so they are read from the media row on
     * every call and never cached. Only a Windows seat with a WIM task that
     * passes ImagingEngine::hostTaskRefusal(), with a node that passes
     * wimTransportRefusal(), gets them. A media in the middle of a swap has
     * empty hashes and is not picked. A task in progress gets nothing; one
     * that only waits for a slot (Checked In) still does.
     *
     * The block also carries what wimboot injects on the PXE path: the
     * script and winpeshl.ini, hashed from the disk on every call, and the
     * fog.ini values of service/winpe/config.php. Not ip=: a poll can
     * arrive on any of the server's addresses, so it would move the
     * revision. Without any one of these there is no block.
     *
     * fogmac and fogtaskid name this host and its waiting task (#4563), as
     * the boot menu does for a start from the network. By its network cards
     * WinPE could get the task of another host, the owner of a shared
     * adapter. A host with no MAC that WinPE can use gets no block. The agent
     * then uses PXE, and the boot menu says what is wrong with the MAC.
     *
     * A failure here is logged and answers null: a poll never fails for this
     * block, and without it the agent uses PXE.
     *
     * @param Host $Host the principal
     * @param Task $Task the host's waiting task
     *
     * @return array|null
     */
    private static function _winpeMedia(Host $Host, Task $Task)
    {
        try {
            if (!Seat::isWindows($Host)) {
                return null;
            }
            // A task in progress has been checked in, so a disk may be half
            // written or a capture half sent. The agent must not run it again.
            if ((int)$Task->get('stateID') === (int)self::getProgressState()) {
                return null;
            }
            // An archived generation is Partclone and runs only in FOS
            // (#3332), whatever engine the image has now.
            if (ArchiveUnicast::selected($Task)) {
                return null;
            }
            $TaskType = $Task->getTaskType();
            $Image = $Task->getImage();
            if (ImagingEngine::WIM !== $Image->get('engine')) {
                return null;
            }
            // BootMenuBase::getTasking() refuses a WIM task for this MAC.
            if ($Host->get('mac')->isImageIgnored()) {
                return null;
            }
            if ('' !== ImagingEngine::hostTaskRefusal($Task, $TaskType, $Image, $Host)) {
                return null;
            }
            $media = WinpeMedia::forWimTask(false, false);
            if (null === $media) {
                return null;
            }
            $id = (int)$media->get('id');
            $files = [];
            foreach (WinpeStore::KEYS as $key) {
                $files[$key] = [
                    // Relative to the FOG web root.
                    'path' => 'service/ipxe/'
                        . SiteBootFiles::winpeFileName($id, $key),
                    'sha256' => (string)$media->get($key . 'SHA256'),
                    'size' => (int)$media->get($key . 'Size')
                ];
            }
            $root = self::$_winpeRoot ?? FOG_WEB_DIR . DS;
            foreach (self::WINPE_SCRIPTS as $key => $path) {
                $file = $root . $path;
                // One read, so the hash and the size are of the same bytes.
                $data = is_file($file) && is_readable($file)
                    ? file_get_contents($file)
                    : false;
                if (false === $data || '' === $data) {
                    return null;
                }
                $files[$key] = [
                    'path' => $path,
                    'sha256' => hash('sha256', $data),
                    'size' => strlen($data)
                ];
            }
            $config = WinpeConfig::values(WinpeConfig::requestWeb());
            if (null === $config) {
                return null;
            }
            $named = WinpeConfig::postedTask(
                strtolower(BootMenuBase::taskMac($Host)),
                (string)(int)$Task->get('id')
            );
            if ([] === $named) {
                return null;
            }
            if (!self::_winpeNodeAdmits($Task, $TaskType, $Image, $config)) {
                return null;
            }
            $config[WinpeConfig::MAC_FIELD] = $named[0];
            $config[WinpeConfig::TASK_FIELD] = $named[1];
            return ['id' => $id, 'files' => $files, 'config' => $config];
        } catch (\Throwable $e) {
            error_log(
                'FOG agent WinPE media: ' . self::shortName($e) . ': '
                . $e->getMessage()
            );
            return null;
        }
    }
    /**
     * Whether any node of the image could serve this WIM task (#3388): an
     * enabled node of the image's storage groups, for a capture a master,
     * that ImagingEngine::wimTransportRefusal() admits.
     *
     * The script wipes a disk before it can learn that a transfer fails, and
     * WIM has no NFS fallback. service/hostinfo.php chooses the node when the
     * script asks, partly by load, so the choice is not made here: the
     * revision would flap. Each node is tried on a clone of the task, and
     * nothing is saved.
     *
     * @param Task     $Task     the host's waiting task
     * @param TaskType $TaskType its type
     * @param Image    $Image    its image
     * @param array    $config   the web address and pin of fog.ini
     *
     * @return bool
     */
    private static function _winpeNodeAdmits(Task $Task, $TaskType, $Image, array $config)
    {
        $find = [
            'storagegroupID' => (array)$Image->get('storagegroups'),
            'isEnabled' => 1
        ];
        if ($TaskType->isCapture()) {
            $find['isMaster'] = 1;
        }
        foreach (Route::getIds('storagenode', $find) as $nodeID) {
            $StorageNode = new StorageNode($nodeID);
            if (!$StorageNode->isValid()) {
                continue;
            }
            $NodeTask = clone $Task;
            $NodeTask->set('storagenodeID', $StorageNode->get('id'))
                ->set('storagegroupID', $StorageNode->get('storagegroupID'));
            if ('' === ImagingEngine::wimTransportRefusal(
                $NodeTask,
                $TaskType,
                $Image,
                $StorageNode,
                $config['web'],
                $config['pin']
            )) {
                return true;
            }
        }
        return false;
    }
    /**
     * The desired state, with its revision.
     *
     * @param Host   $Host the principal
     * @param array  $body the decoded poll body; its declared features
     *                     shape what is sent (software backends, snapin
     *                     node source)
     * @param string $ip   the agent's address, for the snapin node source
     *
     * @return array
     */
    public static function desired(Host $Host, array $body = [], string $ip = '')
    {
        $capabilities = self::capabilities($Host);
        $state = ['capabilities' => $capabilities];
        if (in_array('hostname', $capabilities, true)) {
            $state['hostname'] = [
                'name' => (string)$Host->get('name'),
                // The host's "Enforce Hostname | AD Join Reboots" flag: may
                // the agent reboot to finish a rename. The agent's reboot
                // coordinator owns the when; this is only the permission.
                'enforce' => (bool)$Host->get('enforce')
            ];
            // A rename of a domain member held by the join cooldown says
            // when it may go ahead, so the agent can report it as pending
            // instead of failed (design 0017). Present only while it
            // waits, so its appearing and going move the revision.
            $wait = DirectoryJoin::renameWait($Host);
            if ('' !== $wait) {
                $state['hostname']['wait_until'] = $wait;
            }
        }
        if (in_array('taskreboot', $capabilities, true)) {
            // What Client\Jobs answers the old client: a task in a state
            // that needs the machine to boot into FOS. Present only while
            // one waits, so queueing or canceling a task moves the
            // revision and the agent fetches the change on its next poll.
            $Task = $Host->get('task');
            $state['task'] = null;
            if ($Task->isValid() && $Task->isInitNeededTasking()) {
                $state['task'] = [
                    'id' => (int)$Task->get('id'),
                    'type' => (string)$Task->getTaskTypeText(),
                    // FOG_TASK_FORCE_REBOOT: reboot for the task even
                    // with users logged in.
                    'force' => (bool)self::getSetting('FOG_TASK_FORCE_REBOOT')
                ];
                // Absent, not null, when there is nothing to stage (#3388).
                $winpe = self::_winpeMedia($Host, $Task);
                if (null !== $winpe) {
                    $state['task']['winpe'] = $winpe;
                }
            }
        }
        if (in_array('certificates', $capabilities, true)) {
            // The CA certificates the computer has to trust (ADR 0073).
            // Omitted on any error: no block means "do nothing", and an
            // empty list removes certificates.
            $certificates = CertificateSet::desired($Host);
            if (null !== $certificates) {
                $state['certificates'] = $certificates;
            }
        }
        if (in_array('snapin', $capabilities, true)) {
            // The host's snapin queue in run order (Agent\Snapins). Tasks
            // leave it as they complete, so the revision moves with the
            // queue and an empty list is the resting state.
            $state['snapins'] = Snapins::queue(
                $Host,
                Snapins::nodeSourceRequested($body),
                $ip
            );
        }
        if (in_array('software', $capabilities, true)) {
            // The desired package set in run order with the drift
            // interval (Agent\SoftwareSet). Status reports do not touch
            // it, so a reporting host does not move its own revision.
            $state['software'] = SoftwareSet::desired(
                $Host,
                SoftwareSet::requested($body),
                $ip
            );
        }
        if (in_array('printers', $capabilities, true)) {
            // The resolved printer set and the mode, in words (design 0010
            // section 5). Resolved through the same call PrinterClient
            // makes, so the agent and the legacy client cannot be told
            // different things about one host. Results do not touch it, so
            // a reporting host does not move its own revision.
            $state['printers'] = PrinterSet::desired($Host);
        }
        if (in_array('directory', $capabilities, true)) {
            // Design 0009 section 6, and the only block that ever carries a
            // credential. Null for nearly every host, and every reason for
            // null is a reason not to put a join account on a machine --
            // see DirectoryJoin::desired(). Omitted entirely when null so
            // the wire says nothing rather than saying "no credential".
            $directory = DirectoryJoin::desired($Host);
            if (null !== $directory) {
                $state['directory'] = $directory;
            }
        }
        if (in_array('activation', $capabilities, true)) {
            // Design 0016: the host's product key, for the agent to install
            // and activate. Omitted, not sent empty, when there is nothing
            // to install: absent means "do nothing", and the agent never
            // uninstalls a key.
            $activation = self::_activation($Host);
            if (null !== $activation) {
                $state['activation'] = $activation;
            }
        }
        if (in_array('wake', $capabilities, true)) {
            // Design 0011: FOG hosts on this machine's own links that are
            // waiting to be woken. Null for essentially every host on
            // essentially every poll -- a wake is rare and pending for
            // minutes -- so the block is omitted entirely rather than
            // sent empty. There is no destination in it: the agent
            // broadcasts on its own interfaces, so it cannot be aimed.
            $wake = WakeRelay::desired($Host);
            if (null !== $wake) {
                $state['wake'] = $wake;
            }
        }
        if (in_array(Update::CAPABILITY, $capabilities, true)) {
            // The version this host should be running. Nothing else: what
            // that version is comes from a manifest FOG Project signed,
            // which the agent checks against a root compiled into itself.
            // This server picks which published version runs here; it
            // cannot publish one, and that is what makes an unattended
            // update channel safe to point at every machine.
            $state['update'] = Update::desired($Host);
        }
        if (in_array('power', $capabilities, true)) {
            // Design 0004. Schedules are what Client\PM hands the legacy
            // client: the host's own rows and its groups' grants through
            // the resolver, minus `wol`, which the server sends itself
            // (TaskScheduler) since a sleeping machine cannot ask. The
            // agent fires them with its own cron matcher. On-demand rows
            // are the task half: present until the agent reports it
            // accepted them (result(), below), so an admin's click moves
            // the revision and the agent fetches it on its next poll.
            $hostID = (int)$Host->get('id');
            $resolved = Resolver::resolvePowerManagement([$hostID]);
            $schedules = [];
            foreach ($resolved[$hostID] ?? [] as $schedule) {
                if ('wol' === $schedule['action']) {
                    continue;
                }
                $schedules[] = [
                    'cron' => (string)$schedule['cron'],
                    'action' => (string)$schedule['action']
                ];
            }
            $ondemand = [];
            foreach (self::_ondemand($hostID) as $row) {
                $ondemand[] = [
                    'id' => (int)$row['pmID'],
                    'action' => (string)$row['pmAction']
                ];
            }
            $state['power'] = [
                'schedules' => $schedules,
                'ondemand' => $ondemand
            ];
        }
        if (in_array('autologout', $capabilities, true)) {
            // Design 0014. getAlo() is the legacy accessor unchanged: the
            // host's own hostAutoLogOut row falling back to the global
            // FOG_CLIENT_AUTOLOGOFF_MIN, where 0 disables.
            //
            // The five-minute floor is applied here AND on the agent. That
            // is not belt and braces for its own sake: a two-minute idle
            // timer logs people off while they are reading the screen, and
            // the client that used to enforce this refused it in
            // FOG\Client\Autologout::json(). Sending nothing at all below
            // the floor is what makes the agent forget a policy it had.
            $minutes = (int)$Host->getAlo();
            if ($minutes >= 5) {
                $state['autologout'] = [
                    'minutes' => $minutes,
                    'warn_seconds' => (int)self::getSetting(
                        'FOG_CLIENT_AUTOLOGOFF_WARN'
                    )
                ];
            }
            // No 'message': the agent carries a sensible default, and a
            // string set here would be one the server cannot translate into
            // the language of whoever is sitting at the machine.
        }
        if (count($capabilities) > 0) {
            // The policy every reboot obeys, whatever asked for it:
            // FOG_GRACE_TIMEOUT is the warning logged-in users get.
            $state['reboot'] = [
                'grace' => (int)self::getSetting('FOG_GRACE_TIMEOUT')
            ];
        }
        $state['revision'] = self::revision($state);
        return $state;
    }

    /**
     * The revision of a desired state: a digest of everything but itself.
     *
     * @param array $state the desired state, revision ignored
     *
     * @return string 16 hex characters
     */
    public static function revision(array $state)
    {
        unset($state['revision']);
        ksort($state);
        return substr(hash('sha256', (string)json_encode($state)), 0, 16);
    }

    /**
     * Records what the agent did with one capability.
     *
     * @param Host  $Host the principal
     * @param array $body revision, capability, status, detail, and
     *                    optionally item (id plus what the capability's
     *                    report class reads)
     *
     * @throws \RuntimeException 400 on a body that is not a result; an
     *                           item report's own codes (404, 409, 503)
     *
     * @return string|null the outcome of an item report, else null
     */
    public static function result(Host $Host, array $body)
    {
        $capability = (string)($body['capability'] ?? '');
        if (!isset(self::CAPABILITIES[$capability])
            && !in_array($capability, self::RESULT_SOURCES, true)
        ) {
            throw new \RuntimeException('unknown capability', 400);
        }
        $status = (string)($body['status'] ?? '');
        if (!in_array($status, self::RESULT_STATUSES, true)) {
            throw new \RuntimeException('unknown status', 400);
        }
        // A report about one thing under the capability goes to that
        // capability's report class, which keeps the row and answers the
        // outcome. One route for every kind of report: a new artifact
        // type is a new entry here, never a new path (protocol-v1.md).
        $item = $body['item'] ?? null;
        if (is_array($item)) {
            $class = self::ITEM_REPORTS[$capability] ?? null;
            if (null === $class) {
                throw new \RuntimeException('capability has no item reports', 400);
            }
            return (string)$class::report($Host, (int)($item['id'] ?? 0), $item);
        }
        $revision = substr(preg_replace('/[^a-f0-9]/', '', (string)($body['revision'] ?? '')), 0, 16);
        $detail = mb_substr(trim((string)($body['detail'] ?? '')), 0, Audit::MAX_DETAIL);
        if ('power' === $capability && 'applied' === $status) {
            // The agent accepted the host's on-demand actions: they are
            // consumed, the way Client\PM consumes them on read for the
            // legacy client, except here only once the agent has them.
            self::_consumeOndemand((int)$Host->get('id'));
        }
        if (Update::CAPABILITY === $capability) {
            self::_updateResult($Host, $status, $detail);
            return null;
        }
        Audit::record(
            [
                'type' => 'agent.result',
                'subjectType' => 'host',
                'subjectID' => (int)$Host->get('id'),
                'subjectLabel' => (string)$Host->get('name'),
                'renderable' => 1,
                'text' => sprintf(
                    '%s %s at revision %s%s',
                    $capability,
                    $status,
                    $revision,
                    '' === $detail ? '' : ': ' . $detail
                ),
                'authSource' => Principal::AUTH_SOURCE
            ]
        );
        return null;
    }

    /**
     * Records what an agent did with a version it was told to run.
     *
     * Split out from the generic agent.result row because a self-update is
     * the one capability whose outcome has to be answerable across the
     * FLEET rather than per host: "which machines refused 0.4.2" is a
     * question you ask once during a rollout and cannot ask of free text.
     * So the verdict is distilled onto the host as a filterable state
     * (design 0015 section 12) and the narrative goes to an audit row typed
     * by what happened (section 13).
     *
     * These rows replace the agent.result row rather than joining it. Two
     * rows saying the same thing in different words would double every
     * entry in the host's Agent Activity tab, and the typed one is strictly
     * the more useful: it survives being filtered on, which 'agent.result'
     * with the word 'update' inside its text does not.
     *
     * @param Host   $Host   the reporting host
     * @param string $status the result status
     * @param string $detail the result detail
     *
     * @return void
     */
    private static function _updateResult(Host $Host, $status, $detail)
    {
        $state = Update::classify($status, $detail);
        // Written through the seat for agentPoll()'s reason: Host::save()
        // rewrites the MAC association, and this rides a poll. record() also
        // keeps the in-memory host consistent with the row just written, so
        // anything later in this same request reads the new state rather
        // than the one the poll loaded.
        Seat::record($Host, ['agentUpdateState' => $state]);
        $type = Update::auditType($status, $detail);
        if ('' === $type) {
            return;
        }
        $text = Update::auditText(
            $type,
            (string)$Host->get('agentVersion'),
            Update::version($Host),
            $detail
        );
        Audit::record(
            [
                'type' => $type,
                'subjectType' => 'host',
                'subjectID' => (int)$Host->get('id'),
                'subjectLabel' => (string)$Host->get('name'),
                'renderable' => 1,
                'text' => $text,
                // ADR 0021 decision 4: machine-originated, so it says
                // plainly that no authorization was consulted rather than
                // borrowing whatever actor happened to be around.
                'createdBy' => Audit::MACHINE_ACTOR,
                'authSource' => Principal::AUTH_SOURCE,
                'permission' => ''
            ]
        );
    }

    /**
     * Stores the fact blocks a poll carried, and answers what is still
     * wanted from this host.
     *
     * The mirror image of desired(): there the server holds a revision and
     * sends state when the agent's is stale; here the server holds a hash
     * per fact kind and asks for a block when it has none. Either way the
     * expensive thing crosses the wire only when it has moved.
     *
     * The hash is computed here rather than taken from the agent. Two
     * reasons: the server must not trust a caller's claim that its content
     * is unchanged, and a hash the server computes is one it can compare
     * against a block it actually received -- which is what lets an
     * identical resend skip the whole reconcile.
     *
     * @param Host  $Host the host the certificate bound
     * @param array $body the poll request
     *
     * @return array want_<kind> => bool, for the poll answer
     */
    public static function facts(Host $Host, array $body)
    {
        // Always stated, never omitted: an agent cannot tell an absent
        // JSON boolean from a false one, and "this server does not want
        // facts" has to reach a host whose admin just turned the setting
        // off. An agent too old to read it keeps sending, which the
        // ignore below handles.
        $answer = ['collect_facts' => self::factsEnabled()];
        if (!$answer['collect_facts']) {
            // Gate off: never ask, and ignore a block that arrives anyway
            // (an agent that was collecting before the setting changed, or
            // one still on its way to hearing about it).
            return $answer;
        }
        $hostID = (int)$Host->get('id');
        // One seat answer for the whole poll: the fact hash skip below and
        // the placement move after the loop must agree on it.
        $directorySeat = Seat::isDirectorySeat($Host);
        // A Deploy replaces the disk, and with it the agent's own record of
        // what it last sent. An image can carry an older record that matches
        // the new disk, so the agent sends nothing and the server keeps the
        // old disk's facts for good (forum 18344: a re-imaged workgroup PC
        // stayed "joined" and every rejoin blocked). A hash stored before the
        // host's last completed Deploy is treated as missing, once.
        $deployEnd = self::_lastDeployEnd($hostID);
        foreach (self::FACT_REPORTS as $kind => $class) {
            // DirectoryFacts::report() drops a block from any seat but the
            // directory seat. The hash is per host, so storing it for that
            // block would mark the directory seat's next identical block as
            // already recorded, and hostDirectory would keep an older value.
            // Never ask that seat for it either.
            if ('directory' === $kind && !$directorySeat) {
                $answer['want_directory'] = false;
                continue;
            }
            // The stored hash key; the answer key below stays want_<kind>.
            $key = self::_factKey($kind);
            list($stored, $updated) = self::_factState($hostID, $key);
            $stale = '' !== $stored && self::factPredatesDeploy($updated, $deployEnd);
            $block = $body[$kind] ?? null;
            if (is_array($block)) {
                $hash = substr(
                    hash('sha256', (string)json_encode($block)),
                    0,
                    16
                );
                // A stale hash is stored again in full even when the new disk
                // sends the same content, so the row's report time moves past
                // the Deploy (Directory Membership "Reported").
                if ($stale || $hash !== $stored) {
                    $failed = PDODB::$failedQueries;
                    $class::report($Host, $block);
                    if ($failed !== PDODB::$failedQueries) {
                        // Not stored: keep the old hash and ask again (#4554).
                        $answer['want_' . $kind] = true;
                        continue;
                    }
                    self::_setFactHash($hostID, $key, $hash);
                    $stored = $hash;
                } else {
                    // Same content, so nothing to write but something to
                    // record: this is the host's last known good report.
                    self::_setFactHash($hostID, $key, $hash);
                    // The Remote FOG export sends the time of the last
                    // hardware report, and this is one (#3089).
                    if ('inventory' === $kind && InventoryFacts::hasHardware($block)) {
                        InventoryFacts::recordObservation($hostID, $block);
                    }
                }
                // Sent from the current disk, so the stored hash is now fresh.
                $stale = false;
            }
            $answer['want_' . $kind] = '' === $stored || $stale;
        }

        // The acting half of directory membership (design 0009 section 5),
        // and the one place in facts() that does something rather than
        // record something. It runs on every poll rather than off the
        // report above, because a report only happens when the MACHINE's
        // membership moved, and the other source of drift is an admin
        // editing the host's OU -- which no machine will ever report.
        //
        // Under the facts gate on purpose: placement decides what to do from
        // what the host observed, so an install that collects nothing has
        // nothing to decide from.
        //
        // Only the directory seat's poll moves the computer object
        // (fog-agent#53): every directory action follows one seat.
        if ($directorySeat) {
            DirectoryFacts::place($Host);
        }

        return $answer;
    }

    /**
     * Records the host's reported user sessions.
     *
     * Deliberately not a FACT_REPORTS entry. Facts are hash-gated by the
     * server, and a session set must not be: the open set is also the
     * evidence a session is still alive, so the agent decides when to send
     * and there is no want_sessions. See design 0008 section 4.
     *
     * @param Host  $Host the host the certificate bound
     * @param array $body the poll request
     *
     * @return array collect_sessions => bool, for the poll answer
     */
    public static function sessions(Host $Host, array $body)
    {
        // Always stated, never omitted, for the same reason collect_facts
        // is: an agent cannot tell an absent JSON boolean from a false one.
        $answer = ['collect_sessions' => self::sessionsEnabled($Host)];
        if (!$answer['collect_sessions']) {
            // Gate off: ignore a block that arrives anyway, from an agent
            // that was collecting before the module was switched off.
            return $answer;
        }
        $block = $body['sessions'] ?? null;
        if (is_array($block)) {
            UserSessions::report($Host, $block);
        }
        return $answer;
    }

    /**
     * Whether this host reports user sessions.
     *
     * Both halves of FOG's module gate, the same way capabilities() reads
     * it: the global switch and the host's resolved module list.
     *
     * @param Host $Host the principal
     *
     * @return bool
     */
    public static function sessionsEnabled(Host $Host)
    {
        $global = self::getGlobalModuleStatus();
        if (empty($global[self::SESSIONS_MODULE])) {
            return false;
        }
        $on = (array)Route::getIds(
            'module',
            ['id' => $Host->resolvedModules()],
            'shortName'
        );
        return in_array(self::SESSIONS_MODULE, $on, true);
    }

    /**
     * Whether this install collects facts at all.
     *
     * @return bool
     */
    public static function factsEnabled()
    {
        return (bool)self::getSetting(self::FACTS_SETTING);
    }

    /**
     * The hostFactState kind under which one fact kind's hash is stored.
     *
     * A per-OS kind gets the authenticated seat's OS appended, so each seat
     * of a dual-boot host keeps its own hash. A seat with no OS uses the
     * bare kind.
     *
     * @param string $kind the fact kind
     *
     * @return string
     */
    private static function _factKey($kind)
    {
        if (!in_array($kind, self::PER_OS_FACTS, true)) {
            return $kind;
        }
        $os = Seat::currentOS();
        if ('' === $os) {
            return $kind;
        }

        return $kind . ':' . $os;
    }

    /**
     * The hash the server holds for one host and fact kind, and when it
     * recorded it. One row read for both.
     *
     * @param int    $hostID the host
     * @param string $kind   the fact kind
     *
     * @return string[] [hash, updated], both '' when there is no row
     */
    private static function _factState($hostID, $kind)
    {
        $id = self::_factStateID($hostID, $kind);
        if (0 === $id) {
            return ['', ''];
        }
        $row = new HostFactState($id);

        return [(string)$row->get('hash'), (string)$row->get('updated')];
    }

    /**
     * When the host's newest Deploy task completed, '' when it has none.
     * Only the newest Deploy counts: an older complete one is already
     * covered by the facts sent after it.
     *
     * @param int $hostID the host
     *
     * @return string the task's end time in the storage zone, or ''
     */
    private static function _lastDeployEnd($hostID)
    {
        $q = self::$DB->link()->prepare(
            'SELECT taskStateID, taskStateChangedTime FROM tasks WHERE taskHostID = ? AND taskTypeID IN ('
            . implode(',', TaskType::deployIDs())
            . ') ORDER BY taskID DESC LIMIT 1'
        );
        $q->execute([(int)$hostID]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!is_array($row) || (int)$row['taskStateID'] !== (int)self::getCompleteState()) {
            return '';
        }

        return (string)$row['taskStateChangedTime'];
    }

    /**
     * Whether a stored fact was recorded before a Deploy ended. Pure, so the
     * tests can run it without a database. Both times are in the storage
     * zone. An unreadable stored time counts as before the Deploy: asking
     * the agent again costs one block, and keeping a wrong record costs
     * the host its directory actions.
     *
     * @param string $updated   the hostFactState time
     * @param string $deployEnd the Deploy's end time, '' for no Deploy
     *
     * @return bool
     */
    public static function factPredatesDeploy($updated, $deployEnd)
    {
        if ('' === (string)$deployEnd) {
            return false;
        }
        try {
            $end = new \DateTimeImmutable((string)$deployEnd, self::storageTimeZone());
            if ((int)$end->format('Y') < 1970) {
                return false; // A zero date is no Deploy end.
            }
            if ('' === trim((string)$updated)) {
                return true;
            }
            $at = new \DateTimeImmutable((string)$updated, self::storageTimeZone());
            return (int)$at->format('Y') < 1970 || $at < $end;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The hostFactState row id for one host and fact kind, 0 for none.
     *
     * @param int    $hostID the host
     * @param string $kind   the fact kind
     *
     * @return int
     */
    private static function _factStateID($hostID, $kind)
    {
        $ids = Route::getIds(
            'hostfactstate',
            ['hostID' => (int)$hostID, 'kind' => $kind],
            'id'
        );

        return (int)(array_shift($ids) ?: 0);
    }

    /**
     * Records the hash and the time for one host and fact kind.
     *
     * @param int    $hostID the host
     * @param string $kind   the fact kind
     * @param string $hash   the hash of the block just stored
     *
     * @return void
     */
    private static function _setFactHash($hostID, $kind, $hash)
    {
        (new HostFactState(self::_factStateID($hostID, $kind)))
            ->set('hostID', (int)$hostID)
            ->set('kind', $kind)
            ->set('hash', $hash)
            ->set('updated', self::niceDate()->format('Y-m-d H:i:s'))
            ->save();
    }

    /**
     * The host's pending on-demand power rows: an admin's "shutdown now"
     * or "reboot now" from the host list, stored as powerManagement rows
     * with pmOndemand = 1 and no cron fields.
     *
     * @param int $hostID the host
     *
     * @return array rows with pmID and pmAction
     */
    private static function _ondemand($hostID)
    {
        $out = [];
        $find = [
            'hostID' => (int)$hostID,
            'onDemand' => 1,
            'action' => ['shutdown', 'reboot']
        ];
        foreach (Route::getIds('powermanagement', $find, 'id') as $id) {
            $PM = new PowerManagement((int)$id);
            $out[] = [
                'pmID' => (int)$PM->get('id'),
                'pmAction' => (string)$PM->get('action')
            ];
        }
        return $out;
    }

    /**
     * Deletes the host's on-demand power rows once the agent has them.
     *
     * @param int $hostID the host
     *
     * @return void
     */
    private static function _consumeOndemand($hostID)
    {
        Route::deletemass(
            'powermanagement',
            [
                'onDemand' => [1],
                'hostID' => (int)$hostID,
                'action' => ['shutdown', 'reboot']
            ]
        );
    }
}
