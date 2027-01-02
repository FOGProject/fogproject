<?php
/**
 * Handles snapins for the host
 *
 * PHP version 7.4+
 *
 * @category SnapinClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Client;

use FOG\TaskHandling\TaskOrder;

use FOG\Agent\Snapins;
use FOG\Audit\Audit;
use FOG\Boot\FosTlsPin;
use FOG\Boot\UbootTftpSync;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\SnapinTask;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Managers\SnapinJobManager;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\TaskManager;
use FOG\Router\Route;

/**
 * Handles snapins for the host
 *
 * @category SnapinClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinClient extends FOGClient
{
    /**
     * Module associated shortname
     *
     * @var string
     */
    public $shortName = 'snapinclient';

    /**
     * The site node that serves a snapin to a legacy client, or null.
     *
     * The lowest-id node of the client's scope that is in one of the snapin's
     * groups, has an address and, on an https request, serves https with a
     * proved pin. The pin rule means an https client is never sent to a node
     * it would reach over http; with no such node the caller uses the master.
     *
     * @param Snapin $Snapin the snapin
     * @param string $ip     the client's address
     * @param bool   $https  whether the request came in over https
     * @param array  $io     seams for Snapins::siteNodes()
     * @param Host|null $Host the client's host: its site scope pin wins over
     *                        its address (#2959)
     *
     * @return StorageNode|null
     */
    public static function siteNode(
        Snapin $Snapin,
        string $ip,
        bool $https,
        array $io = [],
        ?Host $Host = null
    ) {
        if ('' === $ip) {
            return null;
        }
        foreach (Snapins::siteNodes($Snapin, $ip, $io, $Host) as $node) {
            if ('' === trim((string)$node->get('ip'))) {
                continue;
            }
            if ($https
                && (1 !== (int)$node->get('serveHttps')
                || !FosTlsPin::isPin((string)$node->get('tlsPin')))
            ) {
                continue;
            }
            // The URL the client downloads from. json() never builds it:
            // StorageNode declares $location_url, so its property_exists()
            // guard is always true and a master pick sends '' (the client
            // then uses its own server). A site pick must name the node.
            $node->location_url = sprintf(
                '%s://%s/%s',
                $https ? 'https' : 'http',
                self::urlHost(trim((string)$node->get('ip'))),
                trim((string)$node->get('webroot'), '/')
            );
            return $node;
        }
        return null;
    }

    /**
     * Whether a SNAPIN_GROUP or SNAPIN_NODE listener chose a valid answer.
     *
     * @param mixed $StorageGroup the SNAPIN_GROUP slot
     * @param mixed $StorageNode  the SNAPIN_NODE slot
     *
     * @return bool
     */
    private static function _hookAnswered($StorageGroup, $StorageNode): bool
    {
        return ($StorageGroup instanceof StorageGroup
            && $StorageGroup->isValid())
            || ($StorageNode instanceof StorageNode
            && $StorageNode->isValid());
    }

    /**
     * Function returns data that will be translated to json
     *
     * @return array{error: string}|array{snapins: list<array<string, mixed>>}|void
     * @throws Exception
     */
    public function json()
    {
        $HostName = self::$Host->get('name');
        $Task = TaskOrder::next(self::$Host);
        $SnapinJob = self::$Host->get('snapinjob');
        if ($Task->isValid() && !$Task->isSnapinTasking()) {
            return [
                'error' => 'it'
            ];
        }
        // An older request may already have loaded the parent of an unbound
        // job. Keep that identity when the parent leaves the live queue.
        $legacy = !$Task->isValid() && !(int)$SnapinJob->get('taskID')
            ? self::$Host->get('task') : $Task;
        $Task = TaskOrder::snapinParent($SnapinJob, $legacy);
        if (!TaskOrder::mayHandOffSnapinJob($SnapinJob)) {
            return [
                'error' => 'ns'
            ];
        }
        $SnapinTaskManager = new SnapinTaskManager();
        $STaskCount = Route::getCount(
            'snapintask',
            [
                'jobID' => $SnapinJob->get('id'),
                'stateID' => self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                )
            ]
        );
        if ($STaskCount < 1) {
            $fileHosts = [];
            // The task, unless another open job needs it (#3447), with its
            // event and log row (#3409). The set() is for the listeners
            // below. When the write fails the job stays open, and the next
            // check-in tries again.
            $hostTasks = $SnapinTaskManager->surplusTasks([$SnapinJob->get('id')]);
            if (!(new TaskManager())->completeTaskRows($hostTasks, $fileHosts)) {
                return ['error' => 'ns'];
            }
            if (in_array((int)$Task->get('id'), $hostTasks, true)) {
                $Task->set('stateID', self::getCompleteState());
            }
            // A job that a cancel ended first is not announced as complete.
            if (false !== $SnapinTaskManager->endJob($SnapinJob, self::getCompleteState())) {
                self::$EventManager->notify(
                    'HOST_SNAPIN_COMPLETE',
                    [
                        'Host' => &self::$Host,
                        'HostName' => &$HostName
                    ]
                );
            }
            UbootTftpSync::removeMany($fileHosts);
            return ['error' => 'ns'];
        }
        $date = self::niceDate()->format('Y-m-d H:i:s');
        $jobID = (int)$SnapinJob->get('id');
        $taskID = $Task->isValid() ? (int)$Task->get('id') : 0;
        // A run that a cancel ended since the load above stays ended, and the
        // client has nothing to run (#3447).
        $live = TaskOrder::withHosts(
            [(int)self::$Host->get('id')],
            static function () use ($SnapinTaskManager, $SnapinJob, $Task): ?bool {
                $host = new Host((int)self::$Host->get('id'));
                $task = TaskOrder::next($host);
                $job = $host->get('snapinjob');
                if (($task->isValid() && !$task->isSnapinTasking())
                    || (int)$job->get('id') !== (int)$SnapinJob->get('id')
                    || !TaskOrder::mayHandOffSnapinJob($job)
                ) {
                    return false;
                }
                $state = TaskOrder::jobStarted($job) ? (int)$job->get('stateID') : self::getCheckedInState();
                $parent = TaskOrder::snapinParent($job, $task->isValid() ? $task : $Task);
                return $SnapinTaskManager->advance($parent, $job, $state);
            }
        );
        if (true !== $live) {
            return ['error' => 'ns'];
        }
        global $sub;
        if ($sub === 'requestClientInfo'
            || basename(self::$scriptname) === 'snapins.checkin.php'
        ) {
            $exitcode = filter_input(INPUT_POST, 'exitcode');
            if (!$exitcode) {
                $exitcode = filter_input(INPUT_GET, 'exitcode');
            }
            $exitdesc = filter_input(INPUT_POST, 'exitdesc');
            if (!$exitdesc) {
                $exitdesc = filter_input(INPUT_GET, 'exitdesc');
            }
            if (!is_numeric($exitcode)) {
                $find = [
                    'stateID' => self::fastmerge(
                        self::getQueuedStates(),
                        (array)self::getProgressState()
                    ),
                    'jobID' => $SnapinJob->get('id')
                ];
                // getList() sets inputoverride, which the old call left off.
                // That is the one behavior change here and it is deliberate:
                // this runs inside the client's POST, so without it listem()
                // parses php://input -- and folds in ?length/?start -- and a
                // request carrying either would silently truncate the snapin
                // list the client is about to run.
                $SnapinTasks = Route::getList(
                    'snapintask',
                    $find,
                    'AND',
                    'sequence'
                );
                if (count($SnapinTasks) < 1) {
                    // There was one at the count above: a cancel ended it,
                    // and ends the job.
                    return ['error' => 'ns'];
                }
                $dispatchSequentially = (bool)$SnapinJob->get('abortOnFail');
                $info = [];
                $info['snapins'] = [];
                $ended = false;
                foreach ($SnapinTasks as &$SnapinTaskData) {
                    $SnapinTask = new SnapinTask($SnapinTaskData->id);
                    if (!$SnapinTask->isValid()) {
                        continue;
                    }
                    $StorageNode = $StorageGroup = null;
                    $Snapin = $SnapinTask->getSnapin();
                    if (!$Snapin->isValid()) {
                        continue;
                    }
                    self::$HookManager->processEvent(
                        'SNAPIN_GROUP',
                        [
                            'Host' => &self::$Host,
                            'Snapin' => &$Snapin,
                            'StorageGroup' => &$StorageGroup,
                        ]
                    );
                    self::$HookManager->processEvent(
                        'SNAPIN_NODE',
                        [
                            'Host' => &self::$Host,
                            'Snapin' => &$Snapin,
                            'StorageNode' => &$StorageNode,
                        ]
                    );
                    $hooked = self::_hookAnswered($StorageGroup, $StorageNode);
                    if (!($StorageGroup instanceof StorageGroup
                        && $StorageGroup->isValid())
                    ) {
                        $StorageGroup = $Snapin->getStorageGroup();
                        if (!$StorageGroup->isValid()) {
                            continue;
                        }
                    }
                    // No hook chose a group or a node: a site node of the
                    // host's address comes before the master (#2892).
                    if (!$hooked) {
                        $StorageNode = self::siteNode(
                            $Snapin,
                            (string)self::$remoteaddr,
                            'https' === self::$httpproto,
                            [],
                            self::$Host
                        );
                    }
                    if (!($StorageNode instanceof StorageNode
                        && $StorageNode->isValid())
                    ) {
                        $StorageNode = $StorageGroup->getMasterStorageNode();
                        if (!$StorageNode->isValid()) {
                            continue;
                        }
                    }
                    if (!property_exists($StorageNode, 'location_url')) {
                        $StorageNode->location_url = sprintf(
                            '%s://%s/%s',
                            self::$httpproto,
                            // Bracket an IPv6 literal: URL host part.
                            self::urlHost($StorageNode->get('ip')),
                            $StorageNode->get('webroot')
                        );
                    }
                    if (str_starts_with($StorageNode->location_url, '://')) {
                        $StorageNode->location_url = self::$httpproto . $StorageNode->location_url;
                    }
                    $path = sprintf(
                        '/%s',
                        trim($StorageNode->get('snapinpath'), '/')
                    );
                    $file = $Snapin->get('file');
                    $filepath = sprintf(
                        '%s/%s',
                        $path,
                        $file
                    );
                    $hash = $Snapin->get('hash');
                    // Canceled since the list was read: not sent (#3447).
                    if (false === $SnapinTaskManager->whileLive(
                        (int)$SnapinTask->get('id'),
                        $jobID,
                        $taskID,
                        static function () use ($SnapinTask, $date) {
                            $SnapinTask->load();
                            return (bool)$SnapinTask
                                ->set('checkin', $date)
                                ->set('stateID', self::getCheckedInState())
                                ->save();
                        }
                    )) {
                        $ended = true;
                        continue;
                    }
                    $action = '';
                    if ($Snapin->get('shutdown')) {
                        $action = 'shutdown';
                    } elseif ($Snapin->get('reboot')) {
                        $action = 'reboot';
                    }
                    $size = self::getFilesize($filepath);
                    $info['snapins'][] = [
                        'pack' => (bool)$Snapin->get('packtype'),
                        'hide' => (bool)$Snapin->get('hide'),
                        'timeout' => $Snapin->get('timeout'),
                        'jobtaskid' => $SnapinTask->get('id'),
                        'jobcreation' => $SnapinJob->get('createdTime'),
                        'name' => $Snapin->get('name'),
                        'args' => $Snapin->get('args'),
                        'action' => $action,
                        'filename' => $Snapin->get('file'),
                        'runwith' => $Snapin->get('runWith'),
                        'runwithargs' => $Snapin->get('runWithArgs'),
                        'hash' => strtoupper($hash),
                        'size' => $size,
                        'url' => rtrim($StorageNode->location_url ?? '', '/'),
                    ];
                    unset($Snapin, $SnapinTask);
                    if ($dispatchSequentially) {
                        // Dispatch one snapin per response when sequential tasking is
                        // enabled so failures can stop later snapins.
                        break;
                    }
                }
                if (count($info['snapins']) < 1) {
                    if ($ended) {
                        return ['error' => 'ns'];
                    }
                    // With its snapin tasks, and with the task of the host
                    // when no other job needs it (#3447).
                    (new SnapinJobManager())->cancel([$jobID], Audit::SOURCE_ANONYMOUS);
                    return ['error' => _('No valid tasks found')];
                }
                return $info;
            } else {
                $this->_closeout($Task, $SnapinJob, $date, $HostName);
            }
        } elseif (basename(self::$scriptname) === 'snapins.file.php') {
            $this->_downloadfile($Task, $SnapinJob, $date, $HostName);
        }
    }

    /**
     * Closes out the snapin tasks
     *
     * @param object $Task the task object
     * @param object $SnapinJob the snapin job object
     * @param string $date the current date
     * @param string $HostName the hostname
     *
     * @return void
     * @throws Exception
     */
    private function _closeout(object $Task, object $SnapinJob, string $date, string $HostName)
    {
        $tID = filter_input(INPUT_POST, 'taskid');
        if (!is_numeric($tID)) {
            $tID = filter_input(INPUT_GET, 'taskid');
        }
        if (!is_numeric($tID)) {
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid task id sent')
                )
            );
        }
        $SnapinTask = new SnapinTask($tID);
        if (!($SnapinTask->isValid()
            && !in_array(
                $SnapinTask->get('stateID'),
                [
                    self::getCompleteState(),
                    self::getCancelledState()
                ]
            ))
        ) {
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid Snapin Tasking')
                )
            );
        }
        $Snapin = $SnapinTask->getSnapin();
        if (!$Snapin->isValid()) {
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid Snapin')
                )
            );
        }
        $exitcode = filter_input(INPUT_POST, 'exitcode');
        if (!$exitcode) {
            $exitcode = filter_input(INPUT_GET, 'exitcode');
        }
        $exitdesc = filter_input(INPUT_POST, 'exitdesc');
        if (!$exitdesc) {
            $exitdesc = filter_input(INPUT_GET, 'exitdesc');
        }
        if (!is_numeric($exitcode)) {
            $exitdesc = trim(
                sprintf(
                    '%s %s',
                    (string)$exitdesc,
                    _('Invalid exit code received; defaulted to 1')
                )
            );
            $exitcode = 1;
        } else {
            $exitcode = (int)$exitcode;
        }
        // The state changes -- task complete, abort-on-fail cancellation,
        // job and host task closed -- are the same for fog-agent and live
        // in one place, so the two clients cannot drift.
        try {
            Snapins::close(self::$Host, $SnapinTask, $exitcode, (string)$exitdesc);
        } catch (\RuntimeException $e) {
            // Ended since the check above: the same answer.
            if (409 !== $e->getCode()) {
                throw $e;
            }
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid Snapin Tasking')
                )
            );
        }
    }

    /**
     * Downloads the client file
     *
     * @param object $Task the task object
     * @param object $SnapinJob the snapin job object
     * @param string $date the current date
     * @param string $HostName the hostname
     *
     * @return void
     * @throws Exception
     */
    private function _downloadfile(object $Task, object $SnapinJob, string $date, string $HostName)
    {
        $tID = filter_input(INPUT_POST, 'taskid');
        if (!is_numeric($tID)) {
            $tID = filter_input(INPUT_GET, 'taskid');
        }
        if (!is_numeric($tID)) {
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid task id')
                )
            );
        }
        $SnapinTask = new SnapinTask($tID);
        if (!$SnapinTask->isValid()) {
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid Snapin Tasking object')
                )
            );
        }
        // Aisle 009: taskid is caller-supplied and was never bound to the job of
        // the host we resolved from the MAC. Without this, any host with a single
        // queued snapin could enumerate task ids and download every snapin binary
        // on the server (the web tier streams them over its own FTP credentials),
        // while flipping other hosts' SnapinTask rows to in-progress. The genuine
        // client only ever sends back a jobtaskid it received from its own job.
        // Same message as the isValid() failure above, so this is not an oracle
        // for "exists but belongs to someone else".
        if ((int)$SnapinTask->get('jobID') !== (int)$SnapinJob->get('id')) {
            throw new \Exception(
                sprintf(
                    '%s: %s',
                    '#!er',
                    _('Invalid Snapin Tasking object')
                )
            );
        }
        // Node choice, in-progress marking and the FTP-backed stream are
        // shared with fog-agent (Agent\Snapins::stream); does not return.
        Snapins::stream(self::$Host, $SnapinTask);
    }
}
