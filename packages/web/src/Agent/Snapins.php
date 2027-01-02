<?php
/**
 * Snapins for an enrolled agent: the queue, the payload, the result.
 *
 * PHP version 7.4+
 *
 * @category Snapins
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\TaskHandling\TaskOrder;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Boot\UbootTftpSync;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\SnapinJob;
use FOG\Items\SnapinTask;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\TaskManager;
use FOG\Net\ContentToken;
use FOG\Net\NetworkScopes;
use FOG\Router\Route;

/**
 * The snapin capability (design 0001 section 7: snapins as payload-only
 * software, the detection rule comes later).
 *
 * The queue is the host's snapin job as the server already builds it --
 * snapinTasks in `sequence` order, which _createSnapinTasking wrote from
 * Resolver::resolveSnapins: the host's own associations first, then its
 * groups' grants, deduplicated. The agent honors that order and never
 * re-sorts. Listing is read-only so the desired state stays idempotent;
 * a task moves to in-progress when its payload is fetched and to
 * complete when its result lands, exactly as the legacy client's
 * SnapinClient does -- stream() and close() ARE that code, shared, so
 * both clients mark tasks and end jobs identically.
 *
 * @category Snapins
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Snapins extends FOGBase
{
    /**
     * stReturnDetails is TEXT; the agent sends the last 4 KB of output and
     * this is the server's own bound on what it keeps.
     */
    const MAX_DETAILS = 4096;

    /**
     * The poll feature an agent declares to be offered a storage node as the
     * source of a snapin (ADR 0046, step 5a).
     */
    const NODE_FEATURE = 'snapin-node-v1';

    /**
     * The globalSettings key of the secret the snapin tokens are signed with.
     * The name matches Route::SENSITIVE_SETTING_PATTERN, so REST redacts it.
     */
    const SECRET_SETTING = 'FOG_AGENT_CONTENT_SECRET';

    /**
     * What a reported run says about itself: the payload ran and the exit
     * code is its own, or it never ran and this names why.
     */
    const STATUS_RAN = 'ran';
    const STATUSES = ['ran', 'hash_mismatch', 'timeout', 'cannot_run'];

    /**
     * What the server decides from the exit code and the snapin's
     * return-code table, the way Intune and SCCM read installer codes.
     */
    const OUTCOME_SUCCESS = 'success';
    const OUTCOME_REBOOT = 'reboot';
    const OUTCOME_RETRY = 'retry';
    const OUTCOME_REBOOT_RERUN = 'reboot_rerun';
    const OUTCOME_FAILED = 'failed';
    // The four classes every return-code table accepts. Keep
    // SNAPIN_OUTCOMES in step: it is this list plus reboot_rerun.
    const OUTCOMES = ['success', 'reboot', 'retry', 'failed'];
    // reboot_rerun is a snapin class only. A software entry runs again at
    // the drift check anyway, so its table does not accept it.
    const SNAPIN_OUTCOMES = ['success', 'reboot', 'retry', 'reboot_rerun', 'failed'];

    /**
     * The return-code table a snapin gets when its own is empty: Intune's
     * defaults for installer exit codes. 3010 and 1641 are the two MSI
     * "installed, reboot to finish" answers, 1618 is "another install is
     * running". Anything not listed is failed.
     */
    const DEFAULT_RETURN_CODES = [
        0 => 'success',
        1707 => 'success',
        3010 => 'reboot',
        1641 => 'reboot',
        1618 => 'retry'
    ];

    /**
     * The tasks still to run for this host, in run order. Empty when the
     * host has no live snapin job.
     *
     * @param Host   $Host       the principal
     * @param bool   $nodeSource the agent declared NODE_FEATURE, so an entry
     *                           may carry a `source` block
     * @param string $ip         the agent's address, for the site node
     * @param Task|null $selected the decision already made for this agent response
     *
     * @return array
     */
    public static function queue(Host $Host, bool $nodeSource = false, string $ip = '', ?Task $selected = null)
    {
        // A deploy queued with snapins creates its snapin job up front, but
        // those snapins are for the system the image puts down. Hand none
        // out while any non-snapin task is active, as the legacy client
        // does ('it', SnapinClient::json()). Running them on the old system
        // and closing the last one completed the deploy task before the
        // machine ever PXE booted (#1875).
        $Task = $selected ?? TaskOrder::next($Host);
        if ($Task->isValid() && !$Task->isSnapinTasking()) {
            return [];
        }
        $SnapinJob = $Host->get('snapinjob');
        if (!TaskOrder::mayHandOffSnapinJob($SnapinJob)) {
            return [];
        }
        $rows = Route::getList(
            'snapintask',
            [
                'jobID' => (int)$SnapinJob->get('id'),
                'stateID' => self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                )
            ],
            'AND',
            'sequence'
        );
        $out = [];
        foreach ($rows as $row) {
            $SnapinTask = new SnapinTask((int)$row->id);
            if (!$SnapinTask->isValid()) {
                continue;
            }
            $Snapin = $SnapinTask->getSnapin();
            if (!$Snapin->isValid()) {
                continue;
            }
            // A snapin limited to one OS (schema 466) is not for the other
            // OS's seat. The task stays queued for the seat that matches.
            $snapinOS = (string)$Snapin->get('os');
            if ('' !== $snapinOS
                && $snapinOS !== Seat::currentOS()
            ) {
                continue;
            }
            $action = '';
            if ($Snapin->get('shutdown')) {
                $action = 'shutdown';
            } elseif ($Snapin->get('reboot')) {
                $action = 'reboot';
            }
            $entry = [
                'task' => (int)$SnapinTask->get('id'),
                'snapin' => (int)$Snapin->get('id'),
                'name' => (string)$Snapin->get('name'),
                'file' => (string)$Snapin->get('file'),
                'size' => (int)$Snapin->get('size'),
                // The hash the SnapinHash scanner maintains; the agent
                // refuses a payload that does not match it.
                'sha512' => strtolower((string)$Snapin->get('hash')),
                'args' => (string)$Snapin->get('args'),
                'run_with' => (string)$Snapin->get('runWith'),
                'run_with_args' => (string)$Snapin->get('runWithArgs'),
                'timeout' => (int)$Snapin->get('timeout'),
                'action' => $action,
                'abort_on_fail' => (bool)$SnapinJob->get('abortOnFail'),
                // A snapin pack: the agent unzips it and replaces
                // [FOG_SNAPIN_PATH] in run_with and run_with_args, as
                // the legacy client did from the same flag.
                'pack' => (bool)$Snapin->get('packtype'),
                // Run before the host's software set. Needs an agent with
                // the matching change; the default keeps software first.
                'before_software' => (bool)$Snapin->get('beforeSoftware'),
                // The agent's revision digest is built from this block. A
                // requeued reboot_rerun task would otherwise give the same
                // block, and an agent that does not know the class (an
                // older fog-agent) would mark the revision applied and
                // never poll the task again. A count that moves moves the
                // revision.
                'reruns' => (int)$SnapinTask->get('reruns')
            ];
            // A storage node that serves this snapin over HTTPS. Only for an
            // agent that declared NODE_FEATURE: an older agent never sees the
            // key, so its entry is the one it always got.
            if ($nodeSource) {
                $source = self::source(
                    $Host,
                    $Snapin,
                    (int)$SnapinTask->get('id'),
                    $ip
                );
                if (null !== $source) {
                    $entry['source'] = $source;
                }
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * Did the request declare the snapin node source feature?
     *
     * @param array $body the decoded JSON body
     *
     * @return bool
     */
    public static function nodeSourceRequested(array $body): bool
    {
        return in_array(self::NODE_FEATURE, (array)($body['features'] ?? []), true);
    }

    /**
     * The secret the snapin tokens are signed with.
     *
     * Same shape as FOGBase::nodeApiKey(): INSERT IGNORE, then read again, so
     * two first polls that race agree on one value. The storage node reads it
     * over its own database connection and passes false: it never makes one.
     *
     * @param bool $create make the row when it is absent
     *
     * @return string the secret, or '' when there is none
     */
    public static function contentSecret(bool $create): string
    {
        // No CSPRNG means no secret, so no source block.
        return self::generatedSecret(
            self::SECRET_SETTING,
            'Secret that signs the snapin download tokens a storage '
            . 'node accepts. Generated automatically; there is '
            . 'nothing to set here, and the FOG Configuration page '
            . 'does not show it. Delete the row to rotate it: the '
            . 'next agent poll makes a new one.',
            'FOG Agent',
            $create
        );
    }

    /**
     * The token for one snapin task. Deterministic on purpose: the desired
     * state revision is a digest of the state, so a random token would move
     * it on every poll.
     *
     * @param int    $taskID   the snapin task
     * @param int    $hostID   the host
     * @param int    $snapinID the snapin
     * @param string $secret   contentSecret()
     *
     * @return string 64 lowercase hex characters
     */
    public static function contentToken(
        int $taskID,
        int $hostID,
        int $snapinID,
        string $secret
    ): string {
        return hash_hmac(
            'sha256',
            "snapin|$taskID|$hostID|$snapinID",
            $secret
        );
    }

    /**
     * The key one storage node checks snapin tokens with (#2998, ADR 0063).
     * It is derived from the root secret and the node record, so a node holds
     * its own key and cannot mint a token for another node. The main server
     * mints each token with the key of the node that serves it.
     *
     * @param int    $nodeID the node record
     * @param string $root   contentSecret()
     *
     * @return string 64 lowercase hex characters
     */
    public static function nodeContentKey(int $nodeID, string $root): string
    {
        return hash_hmac('sha256', 'snapin-node|' . $nodeID, $root);
    }

    /**
     * The storage node that serves one snapin task over HTTPS, or null.
     *
     * Candidates: the SNAPIN_NODE hook's node alone, else the site nodes of
     * the agent's address that are in one of the snapin's storage groups. A
     * node is eligible with serveHttps = 1, an address, a valid pin, and an
     * address that is not this machine (a node on the main server gains
     * nothing over the fallback). The lowest node id wins, never the load:
     * a pick that changes between polls moves the revision.
     *
     * @param Host   $Host   the principal
     * @param Snapin $Snapin the snapin
     * @param int    $taskID the snapin task
     * @param string $ip     the agent's address
     * @param array  $io     seams: hook, siteNodeIDs, groupNodeIDs, node,
     *                       isLocal, secret
     *
     * @return array|null url, pin and token
     */
    public static function source(
        Host $Host,
        Snapin $Snapin,
        int $taskID,
        string $ip,
        array $io = []
    ): ?array {
        $io += self::_sourceIo();
        $candidates = [];
        $hooked = $io['hook']($Host, $Snapin);
        if (null !== $hooked) {
            $candidates[(int)$hooked->get('id')] = $hooked;
        } else {
            // The one site-node rule, shared with the legacy paths.
            $candidates = self::siteNodes($Snapin, $ip, $io, $Host);
        }
        ksort($candidates);
        $pick = null;
        foreach ($candidates as $node) {
            $nodeIP = trim((string)$node->get('ip'));
            if (1 !== (int)$node->get('serveHttps')
                || '' === $nodeIP
                || $io['isLocal']($nodeIP)
                || !FosTlsPin::isPin((string)$node->get('tlsPin'))
            ) {
                continue;
            }
            $pick = $node;
            break;
        }
        if (null === $pick) {
            return null;
        }
        $secret = (string)$io['secret']();
        if ('' === $secret) {
            return null;
        }
        return [
            'url' => ContentToken::urlFor(
                trim((string)$pick->get('ip')),
                (string)$pick->get('webroot')
            ) . '?kind=snapin&task=' . $taskID,
            'pin' => (string)$pick->get('tlsPin'),
            'token' => self::contentToken(
                $taskID,
                (int)$Host->get('id'),
                (int)$Snapin->get('id'),
                // The key of the node that serves it, not the root secret.
                self::nodeContentKey((int)$pick->get('id'), $secret)
            ),
        ];
    }

    /**
     * The site nodes of an address that serve one snapin: the nodes of the
     * address's scope that are enabled in one of the snapin's storage groups
     * and valid, ascending by id. One rule, so source(), the legacy client
     * path and _node() cannot drift apart. A node outside the snapin's groups
     * holds no copy of the file, so it never counts.
     *
     * @param Snapin $Snapin the snapin
     * @param string $ip     the agent's address
     * @param array  $io     seams: siteNodeIDs (fn($ip, ?Host)), groupNodeIDs,
     *                       node
     * @param Host|null $Host the host when known: its site scope pin wins
     *                        over its address (#2959)
     *
     * @return array<int, StorageNode> node id to node
     */
    public static function siteNodes(
        Snapin $Snapin,
        string $ip,
        array $io = [],
        ?Host $Host = null
    ): array {
        $io += self::_sourceIo();
        $nodes = [];
        $ids = array_intersect(
            array_map('intval', $io['siteNodeIDs']($ip, $Host)),
            array_map('intval', $io['groupNodeIDs']($Snapin))
        );
        foreach ($ids as $id) {
            $node = $io['node']((int)$id);
            if (null !== $node) {
                $nodes[(int)$id] = $node;
            }
        }
        ksort($nodes);
        return $nodes;
    }

    /**
     * The default seams of source(): the hook, the database and this
     * machine's addresses.
     *
     * @return array
     */
    private static function _sourceIo(): array
    {
        return [
            'hook' => function (Host $Host, Snapin $Snapin) {
                $node = self::_hooked(
                    'SNAPIN_NODE',
                    [
                        'Host' => &$Host,
                        'Snapin' => &$Snapin,
                        'StorageNode' => null
                    ],
                    'StorageNode'
                );
                return ($node instanceof StorageNode && $node->isValid())
                    ? $node
                    : null;
            },
            'siteNodeIDs' => function (string $ip, ?Host $Host = null): array {
                return NetworkScopes::siteNodeIDsForHost($Host, $ip);
            },
            'groupNodeIDs' => function (Snapin $Snapin): array {
                $groups = [$Snapin->getStorageGroup()];
                $seen = [(int)$groups[0]->get('id')];
                foreach ((array)$Snapin->get('storagegroups') as $groupID) {
                    if (in_array((int)$groupID, $seen, true)) {
                        continue;
                    }
                    $seen[] = (int)$groupID;
                    $groups[] = new StorageGroup($groupID);
                }
                $ids = [];
                foreach ($groups as $group) {
                    foreach ((array)$group->get('enablednodes') as $id) {
                        $ids[] = (int)$id;
                    }
                }
                return $ids;
            },
            'node' => function (int $id) {
                $node = new StorageNode($id);
                return $node->isValid() ? $node : null;
            },
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
            'secret' => function (): string {
                return self::contentSecret(true);
            },
        ];
    }

    /**
     * The task, checked to belong to this host's own job.
     *
     * @param Host $Host   the principal
     * @param int  $taskID the caller-supplied snapin task id
     *
     * @throws \RuntimeException 404 when it is not this host's live task
     *
     * @return SnapinTask
     */
    public static function ownTask(Host $Host, $taskID)
    {
        $SnapinJob = $Host->get('snapinjob');
        $SnapinTask = new SnapinTask((int)$taskID);
        // Same message for "no such task" and "someone else's task", so
        // the id space is not an oracle (the legacy client's Aisle 009
        // guard, kept here for the same reason).
        if (!$SnapinJob->isValid()
            || !$SnapinTask->isValid()
            || (int)$SnapinTask->get('jobID') !== (int)$SnapinJob->get('id')
        ) {
            throw new \RuntimeException('no such snapin task', 404);
        }
        return $SnapinTask;
    }

    /**
     * The payload of one task, for GET /agent/v1/payload/snapin/{id}: the
     * task must be the host's own, and fetching is what marks it in
     * progress. Streams and exits.
     *
     * @param Host $Host   the agent's host
     * @param int  $taskID the snapin task
     *
     * @throws \RuntimeException 404, 503 (see ownTask, stream)
     *
     * @return void
     */
    public static function payload(Host $Host, $taskID)
    {
        self::stream($Host, self::ownTask($Host, (int)$taskID));
    }

    /**
     * Streams the task's payload to the caller and marks the task, job and
     * host task in progress. Does not return.
     *
     * The bytes come over the web tier's own FTP session to the storage
     * node, as they always have: the agent trusts one certificate, the
     * server's, and never a node's.
     *
     * @param Host       $Host       the principal
     * @param SnapinTask $SnapinTask a task ownTask() returned
     *
     * @throws \RuntimeException 503 when no node can serve the file, 404 when
     *                           the task, its job or its host task has ended
     *
     * @return void
     */
    public static function stream(Host $Host, SnapinTask $SnapinTask)
    {
        $Snapin = $SnapinTask->getSnapin();
        if (!$Snapin->isValid()) {
            self::_fail('no such snapin', 404);
        }
        // The file opens before anything is marked: a failed open leaves
        // the task, the job and the host task as they were.
        $fh = self::openStream($Host, $Snapin);
        $file = (string)$Snapin->get('file');
        if (true !== self::markInProgress($Host, $SnapinTask)) {
            // Canceled since the client asked. No file, so it runs nothing.
            fclose($fh);
            self::_fail('no such snapin task', 404);
        }
        self::emit($fh, $file);
    }

    /**
     * Marks the task, job and host task in progress. Shared by stream() and
     * by a storage node that serves the file (ContentEndpoint).
     *
     * One that has ended stays ended, and then nothing is written (#3447).
     *
     * @param Host       $Host       the principal
     * @param SnapinTask $SnapinTask the task being fetched
     *
     * @return bool|null true when every save answered success, false when one
     *                   of the three had ended, null when waiting or a save failed
     */
    public static function markInProgress(Host $Host, SnapinTask $SnapinTask): ?bool
    {
        $hostID = (int)$Host->get('id');
        return TaskOrder::withHosts([$hostID], static function () use ($hostID, $SnapinTask): ?bool {
            $host = new Host($hostID);
            $job = new SnapinJob((int)$SnapinTask->get('jobID'));
            if (!$job->isValid()
                || (int)$job->get('hostID') !== $hostID
                || !in_array((int)$job->get('stateID'), TaskState::getLiveStates(), true)
            ) {
                return false;
            }
            $parentID = (int)$job->get('taskID');
            if ($parentID > 0) {
                $parent = new Task($parentID);
                $state = (int)$parent->get('stateID');
                $deployCompleted = !$parent->isSnapinTasking() && $state === (int)TaskState::getCompleteState();
                if (!$parent->isValid() || (int)$parent->get('hostID') !== $hostID
                    || (!$deployCompleted && !in_array($state, TaskState::getLiveStates(), true))
                ) {
                    return false;
                }
            }
            $task = TaskOrder::next($host);
            if (($task->isValid() && !$task->isSnapinTasking())
                || !TaskOrder::mayHandOffSnapinJob($job)
                || (int)$host->get('snapinjob')->get('id') !== (int)$job->get('id')
            ) {
                return null;
            }
            return (new SnapinTaskManager())->advance(
                TaskOrder::snapinParent($job, $task),
                $job,
                self::getProgressState(),
                $SnapinTask,
                ['return' => -1, 'details' => _('Pending...')]
            );
        });
    }

    /**
     * Opens a snapin's file on the node that serves it and returns the
     * handle. Marks nothing: stream() marks the task after this returns, and
     * a software payload (SoftwareSet::payload()) never marks anything.
     *
     * @param Host   $Host   the principal
     * @param Snapin $Snapin a valid snapin
     *
     * @throws \RuntimeException 503 when no node can serve the file
     *
     * @return resource the open file
     */
    public static function openStream(Host $Host, Snapin $Snapin)
    {
        $StorageNode = self::_node(
            $Host,
            $Snapin,
            (string)self::$remoteaddr
        );
        $path = sprintf('/%s', trim((string)$StorageNode->get('snapinpath'), '/'));
        $file = (string)$Snapin->get('file');
        $filepath = sprintf('%s/%s', $path, $file);
        $host = (string)$StorageNode->get('ip');
        $user = (string)$StorageNode->get('user');
        $pass = (string)$StorageNode->get('pass');
        self::$FOGFTP->username = $user;
        self::$FOGFTP->password = $pass;
        self::$FOGFTP->host = $host;
        // The node's own ftp port; the stream URL below must dial it too.
        $ftpPort = $StorageNode->ftpPort();
        if (!self::$FOGFTP->connect('', $ftpPort)) {
            self::_fail('cannot connect to the storage node', 503);
        }
        // urlHost() brackets an IPv6 node address in the stream URL. The
        // FOGFTP->host above takes the plain address.
        $SnapinFile = sprintf(
            'ftp://%s:%s@%s:%d%s',
            $user,
            urlencode($pass),
            self::urlHost($host),
            $ftpPort,
            $filepath
        );
        $fh = fopen($SnapinFile, 'rb');
        if (false === $fh) {
            self::_fail('cannot read the snapin file', 503);
        }
        return $fh;
    }

    /**
     * Sends an open snapin file to the caller and ends the request. Does not
     * return.
     *
     * @param resource $fh   the handle openStream() returned
     * @param string   $file the snapin's file name, for the download name
     *
     * @return void
     */
    public static function emit($fh, $file)
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename=$file");
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        while (feof($fh) === false) {
            if (($line = fread($fh, 4096)) === false) {
                break;
            }
            echo $line;
            flush();
        }
        fclose($fh);
        exit;
    }

    /**
     * A snapin's return-code table: its own, one `code=class` per line,
     * or the defaults when it has none. Lines that are not a code and a
     * known class are ignored rather than failing the run.
     *
     * @param Snapin $Snapin the snapin
     *
     * @return array code => outcome
     */
    public static function returnCodes(Snapin $Snapin)
    {
        return self::parseReturnCodes(
            (string)$Snapin->get('returnCodes'),
            self::DEFAULT_RETURN_CODES,
            self::SNAPIN_OUTCOMES
        );
    }

    /**
     * An agent's exit code as the signed 32-bit number the columns hold.
     *
     * Forum 18340: Windows exit codes are DWORDs, so the agent reports -1 as
     * 4294967295 and HRESULT 0x80070643 as 2147944003. `stReturnCode` and
     * `sstReturnCode` are signed int(11); under strict sql_mode the save of
     * a value past 2147483647 fails and the row was never written. Folding
     * a DWORD into the signed range makes -1 and 4294967295 the same code,
     * for the column and for a return-code table lookup alike. A value
     * outside the 32-bit range is left as the int it casts to; there is no
     * Windows exit code there.
     *
     * @param mixed $value the exit code as reported
     *
     * @return int the code, in the signed 32-bit range when it was a DWORD
     */
    public static function exitCode($value)
    {
        $value = (int)$value;
        if ($value > 0x7FFFFFFF && $value <= 0xFFFFFFFF) {
            return $value - 0x100000000;
        }
        return $value;
    }

    /**
     * Refuses a result whose row did not save.
     *
     * FOGController::save() answers false when the database refuses the
     * row. Say so to the agent with a 500 rather than answer 200 for a
     * result that was never stored (forum 18340).
     *
     * @param mixed $saved what save() returned
     *
     * @throws \RuntimeException 500 when the save failed
     *
     * @return void
     */
    public static function requireStored($saved)
    {
        if (!$saved) {
            throw new \RuntimeException('the result could not be stored', 500);
        }
    }

    /**
     * Parses a `code=class` table, one per line (commas and semicolons
     * separate too). Classes not in the accepted list are skipped; an
     * empty table is the defaults given.
     *
     * @param string $text     the table as typed
     * @param array  $defaults code => class when the text has none
     * @param array  $classes  the classes this table accepts
     *
     * @return array code => class
     */
    public static function parseReturnCodes($text, array $defaults, array $classes = self::OUTCOMES)
    {
        $table = [];
        foreach (preg_split('/[\r\n,;]+/', (string)$text) as $line) {
            if (!preg_match('/^\s*(-?\d+)\s*=\s*([a-z_]+)\s*$/i', (string)$line, $m)) {
                continue;
            }
            $class = strtolower($m[2]);
            if (in_array($class, $classes, true)) {
                // Folded like a reported code, so 4294967295 and -1 in the
                // table are the same entry (forum 18340).
                $table[self::exitCode($m[1])] = $class;
            }
        }
        return count($table) > 0 ? $table : $defaults;
    }

    /**
     * What one run came to. A payload that never ran failed, whatever
     * the number beside it; one that ran is read against the table, and
     * a code the table does not name is failed unless it is 0.
     *
     * @param Snapin $Snapin   the snapin
     * @param string $status   one of STATUSES
     * @param int    $exitcode the program's exit code
     *
     * @return string one of SNAPIN_OUTCOMES
     */
    public static function outcome(Snapin $Snapin, $status, $exitcode)
    {
        if (self::STATUS_RAN !== $status) {
            return self::OUTCOME_FAILED;
        }
        $table = self::returnCodes($Snapin);
        $exitcode = self::exitCode($exitcode);
        if (isset($table[$exitcode])) {
            return $table[$exitcode];
        }
        return 0 === $exitcode ? self::OUTCOME_SUCCESS : self::OUTCOME_FAILED;
    }

    /**
     * Records the result of one task and, when it was the last, ends the
     * job -- canceling the rest first when the job aborts on failure.
     *
     * The outcome comes from the snapin's return-code table. A retry puts
     * the task back in the queue with its details kept. A reboot_rerun
     * does the same and counts it, up to the snapin's own limit
     * (Snapin::rerunLimit()); past that it is failed. Everything else
     * completes the task. The task row keeps the code (folded by
     * exitCode()), the status (the outcome, or why the payload never ran)
     * and the output.
     *
     * A task that a cancel ended while the payload ran stays canceled, and
     * the late result changes nothing (#3447).
     *
     * @param Host       $Host       the principal
     * @param SnapinTask $SnapinTask a task ownTask() returned
     * @param int        $exitcode   the payload's exit code
     * @param string     $details    the output tail, or the agent's reason
     * @param string     $status     one of STATUSES; the legacy client
     *                               only ever reports a run
     * @param string     $authSource the source of the task.cancel row of an
     *                               abort. The legacy client proves nothing;
     *                               fog-agent proved its key.
     *
     * @throws \RuntimeException 409 when the task is already closed
     *
     * @return string the outcome, one of SNAPIN_OUTCOMES
     */
    public static function close(
        Host $Host,
        SnapinTask $SnapinTask,
        $exitcode,
        $details,
        $status = self::STATUS_RAN,
        $authSource = Audit::SOURCE_ANONYMOUS
    ) {
        if (in_array(
            (int)$SnapinTask->get('stateID'),
            [self::getCompleteState(), self::getCancelledState()],
            true
        )) {
            throw new \RuntimeException('snapin task already closed', 409);
        }
        $Snapin = $SnapinTask->getSnapin();
        if (!$Snapin->isValid()) {
            throw new \RuntimeException('no such snapin', 404);
        }
        $exitcode = self::exitCode($exitcode);
        $details = mb_substr(trim((string)$details), 0, self::MAX_DETAILS);
        $outcome = self::outcome($Snapin, $status, $exitcode);
        $date = self::niceDate()->format('Y-m-d H:i:s');
        $HostName = (string)$Host->get('name');
        $SnapinJob = $Host->get('snapinjob');
        if (self::OUTCOME_REBOOT_RERUN === $outcome) {
            $reruns = (int)$SnapinTask->get('reruns');
            $limit = $Snapin->rerunLimit();
            if ($reruns < $limit) {
                // Back to the queue, like retry, and counted. The agent
                // reboots and runs it again at its next poll.
                self::_storeResult(
                    $Host,
                    $SnapinTask,
                    [
                        'return' => $exitcode,
                        'details' => $details,
                        'status' => $outcome,
                        'reruns' => $reruns + 1,
                        'stateID' => self::getQueuedState()
                    ],
                    true
                );
                return $outcome;
            }
            // The cap: this answer fails the task, and the job continues
            // (or aborts) as for any failure.
            $outcome = self::OUTCOME_FAILED;
            $details = mb_substr(
                sprintf(
                    _('Reboot and run again limit (%d) reached.'),
                    $limit
                ) . "\n" . $details,
                0,
                self::MAX_DETAILS
            );
        }
        $result = [
            'return' => $exitcode,
            'details' => $details,
            'status' => self::STATUS_RAN === $status ? $outcome : $status
        ];
        if (self::OUTCOME_RETRY === $outcome) {
            // Back to the queue, not complete: the next check-in runs it
            // again. The job stays open around it.
            self::_storeResult(
                $Host,
                $SnapinTask,
                $result + ['stateID' => self::getQueuedState()],
                true
            );
            return $outcome;
        }
        self::_storeResult(
            $Host,
            $SnapinTask,
            $result + ['stateID' => self::getCompleteState(), 'complete' => $date]
        );
        self::$EventManager->notify(
            'HOST_SNAPINTASK_COMPLETE',
            [
                'Snapin' => &$Snapin,
                'SnapinTask' => &$SnapinTask,
                'Host' => &$Host,
                'HostName' => &$HostName
            ]
        );
        $live = [
            'jobID' => (int)$SnapinJob->get('id'),
            'stateID' => self::fastmerge(
                self::getQueuedStates(),
                (array)self::getProgressState()
            )
        ];
        $abortedOnFailure = false;
        if ($SnapinJob->get('abortOnFail') && self::OUTCOME_FAILED === $outcome) {
            $abortedOnFailure = true;
            (new SnapinTaskManager())->update(
                $live,
                '',
                [
                    'stateID' => self::getCancelledState(),
                    'return' => $exitcode,
                    'details' => sprintf(
                        _('Aborted due to failure of "%s" with exit code %s'),
                        $Snapin->get('name'),
                        $exitcode
                    ),
                    'complete' => $date
                ]
            );
        }
        if (Route::getCount('snapintask', $live) < 1) {
            $stateID = $abortedOnFailure ? self::getCancelledState() : self::getCompleteState();
            // Only a snapin task ends with its snapins. Any other task
            // (a deploy) is not this job's to complete; see queue(). A task
            // that another open job needs stays (#3447).
            $Task = TaskOrder::snapinParent($SnapinJob, $Host->get('task'));
            $hostTasks = (new SnapinTaskManager())->surplusTasks([$SnapinJob->get('id')]);
            $fileHosts = [];
            // An ended task owes its event and log row. The set() is for the
            // listeners below; the row is already written.
            $TaskManager = new TaskManager();
            $ended = $abortedOnFailure
                ? $TaskManager->cancelTaskRows($hostTasks, $fileHosts, $authSource)
                : $TaskManager->completeTaskRows($hostTasks, $fileHosts);
            if (!$ended) {
                // The job stays open with its task (#3409).
                return $outcome;
            }
            if (in_array((int)$Task->get('id'), $hostTasks, true)) {
                $Task->set('stateID', $stateID);
            }
            // A job that a cancel ended first is not announced as complete.
            if (false !== (new SnapinTaskManager())->endJob($SnapinJob, $stateID)) {
                self::$EventManager->notify(
                    'HOST_SNAPIN_COMPLETE',
                    [
                        'HostName' => &$HostName,
                        'Host' => &$Host
                    ]
                );
            }
            UbootTftpSync::removeMany($fileHosts);
        }
        return $outcome;
    }

    /**
     * Stores the result of a run on its task, unless the task has ended.
     *
     * @param Host       $Host       the principal
     * @param SnapinTask $SnapinTask the task
     * @param array      $fields     the fields to store, the state among them
     * @param bool       $again      the snapin runs again, so its job and its
     *                               host task must be live too
     *
     * @throws \RuntimeException 409 when it has ended, 500 when the write failed
     *
     * @return void
     */
    private static function _storeResult(
        Host $Host,
        SnapinTask $SnapinTask,
        array $fields,
        bool $again = false
    ) {
        $Task = TaskOrder::snapinParent($SnapinTask->getSnapinJob(), $Host->get('task'));
        $stored = (new SnapinTaskManager())->whileLive(
            (int)$SnapinTask->get('id'),
            $again ? (int)$SnapinTask->get('jobID') : 0,
            $again && $Task->isSnapinTasking() ? (int)$Task->get('id') : 0,
            static function () use ($SnapinTask, $fields) {
                $SnapinTask->load();
                foreach ($fields as $key => $value) {
                    $SnapinTask->set($key, $value);
                }
                return (bool)$SnapinTask->save();
            }
        );
        if (false === $stored) {
            throw new \RuntimeException('snapin task already closed', 409);
        }
        self::requireStored($stored);
    }

    /**
     * The agent's report for one task: close it and leave the audit row
     * the host page shows.
     *
     * @param Host  $Host   the principal
     * @param int   $taskID the snapin task
     * @param array $body   status, exit_code, details
     *
     * @throws \RuntimeException 400 on a status that is not one
     *
     * @return string the outcome, for the agent to act on
     */
    public static function report(Host $Host, $taskID, array $body)
    {
        $SnapinTask = self::ownTask($Host, $taskID);
        $name = (string)$SnapinTask->getSnapin()->get('name');
        $status = (string)($body['status'] ?? self::STATUS_RAN);
        if (!in_array($status, self::STATUSES, true)) {
            throw new \RuntimeException('unknown status', 400);
        }
        // close() folds a Windows DWORD to the column's signed range.
        $exitcode = (int)($body['exit_code'] ?? 0);
        $details = (string)($body['details'] ?? '');
        $outcome = self::close($Host, $SnapinTask, $exitcode, $details, $status, Principal::AUTH_SOURCE);
        $summary = self::STATUS_RAN === $status
            ? sprintf('exit %d, %s', $exitcode, $outcome)
            : $status;
        Audit::record(
            [
                'type' => 'agent.result',
                'subjectType' => 'host',
                'subjectID' => (int)$Host->get('id'),
                'subjectLabel' => (string)$Host->get('name'),
                'renderable' => 1,
                'text' => mb_substr(
                    sprintf(
                        'snapin "%s" (task %d) %s%s',
                        $name,
                        (int)$SnapinTask->get('id'),
                        $summary,
                        '' === trim($details) ? '' : ': ' . trim($details)
                    ),
                    0,
                    Audit::MAX_DETAIL
                ),
                'authSource' => Principal::AUTH_SOURCE
            ]
        );
        return $outcome;
    }

    /**
     * Fails the payload download with an HTTP status, then throws.
     *
     * Everything else on this class answers through the REST router, which
     * reads getCode() off the exception and sets the status itself. The
     * payload does not: snapins.file.php reaches stream() through
     * Client\SnapinClient, and FOGClient's constructor catches every
     * exception and prints the message with no status at all. The legacy
     * client saved that 200 body as the snapin, hashed it and reported
     * "Hash does not match" with the same wrong SHA-512 on every retry, so
     * a storage-node or FTP failure read as a permanently corrupt snapin
     * (forum 18253, where a missing /home/fogproject broke vsftpd's chdir).
     * A download has to fail as a download, so set the status here, before
     * the body is written. The code still rides the exception, so the router
     * path is unchanged.
     *
     * @param string $message what failed
     * @param int    $status  the HTTP status to answer with
     *
     * @throws \RuntimeException always
     *
     * @return never
     */
    private static function _fail(string $message, int $status)
    {
        http_response_code($status);
        throw new \RuntimeException($message, $status);
    }

    /**
     * The node that serves this snapin to this host: a hook's choice, else
     * the lowest-id site node of the host's address that is THIS machine,
     * else the master of the snapin's storage group.
     *
     * This runs on the web tier that streams the bytes, so a site node on
     * another machine would send them across the WAN twice (node to here, here
     * to the client). A site node is taken only when it is this machine: that
     * is the node the legacy client was sent to by SnapinClient.
     *
     * @param Host   $Host   the principal
     * @param Snapin $Snapin the snapin
     * @param string $ip     the caller's address; '' skips the site node
     * @param array  $io     seams: hook (event, args, key), siteNodeIDs,
     *                       groupNodeIDs, node, isLocal
     *
     * @throws \RuntimeException 503 when there is none
     *
     * @return StorageNode
     */
    private static function _node(
        Host $Host,
        Snapin $Snapin,
        string $ip = '',
        array $io = []
    ) {
        $io += ['hook' => [self::class, '_hooked']] + self::_sourceIo();
        $HostName = (string)$Host->get('name');
        $StorageGroup = $io['hook'](
            'SNAPIN_GROUP',
            [
                'Host' => &$Host,
                'Snapin' => &$Snapin,
                'StorageGroup' => null,
                'HostName' => &$HostName
            ],
            'StorageGroup'
        );
        $StorageNode = $io['hook'](
            'SNAPIN_NODE',
            [
                'Host' => &$Host,
                'Snapin' => &$Snapin,
                'StorageNode' => null
            ],
            'StorageNode'
        );
        $hookAnswered = ($StorageGroup instanceof StorageGroup
            && $StorageGroup->isValid())
            || ($StorageNode instanceof StorageNode && $StorageNode->isValid());
        if (!$hookAnswered && '' !== $ip) {
            // No hook chose: a site node on this machine beats the master.
            foreach (self::siteNodes($Snapin, $ip, $io, $Host) as $siteNode) {
                $nodeIP = trim((string)$siteNode->get('ip'));
                if ('' !== $nodeIP && $io['isLocal']($nodeIP)) {
                    return $siteNode;
                }
            }
        }
        if (!($StorageGroup instanceof StorageGroup && $StorageGroup->isValid())) {
            $StorageGroup = $Snapin->getStorageGroup();
            if (!$StorageGroup->isValid()) {
                self::_fail('no storage group for this snapin', 503);
            }
        }
        if (!($StorageNode instanceof StorageNode && $StorageNode->isValid())) {
            $StorageNode = $StorageGroup->getMasterStorageNode();
            if (!($StorageNode instanceof StorageNode && $StorageNode->isValid())) {
                self::_fail('no storage node for this snapin', 503);
            }
        }
        return $StorageNode;
    }

    /**
     * Fires a hook event whose listeners answer by filling one slot of the
     * payload, and returns what they left there.
     *
     * @param string $event the event
     * @param array  $args  the payload; $args[$key] is the answer slot
     * @param string $key   the slot
     *
     * @return mixed null when no listener answered
     */
    private static function _hooked($event, array $args, $key)
    {
        $answer = $args[$key];
        $args[$key] = &$answer;
        self::$HookManager->processEvent($event, $args);
        return $answer;
    }
}
