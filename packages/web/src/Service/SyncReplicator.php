<?php
/**
 * Sync path replicator service.
 *
 * PHP version 7.4+
 *
 * @category SyncReplicator
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Items\SyncPath;

/**
 * Sync path replicator service.
 *
 * The sequence lives in FOGReplicator. All that is here is what genuinely
 * differs.
 *
 * One cycle runs three passes: the sync paths, the snapins, then the images.
 * The snapin and image passes used to be their own daemons,
 * FOGSnapinReplicator and FOGImageReplicator (#2336).
 *
 * A sync path is a directory under a node's ftppath (the post-download and
 * post-init scripts, #2322). It replicates like an image: from the master of
 * its primary group to the masters of the groups it is associated with. Two
 * things differ from an image. Every group's master copies every enabled sync
 * path to its own nodes, associated or not, because a group that does not opt
 * in keeps its own scripts and still spreads them. And a file that exists only
 * on a target is deleted only when the item's deleteOnTarget is set.
 *
 * The messages are literal _() calls rather than something the base builds
 * from a noun, and that is deliberate: gettext extracts msgids from the
 * source text, so _("There are no $noun available!") would never translate
 * and would never appear in the .pot -- silently, forever.
 *
 * @category SyncReplicator
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncReplicator extends FOGReplicator
{
    /**
     * The log name the image transfer logs hang from, and the Log Viewer
     * reads them by: fogreplicator.<image>.transfer.<node>.log.
     *
     * @var string
     */
    const IMAGE_TRANSFER_LOG = 'fogreplicator.log';
    /**
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'SYNCREPSLEEPTIME';

    /**
     * Seconds between two looks for a due scheduled Apply while the service
     * waits for its next pass.
     *
     * @var int
     */
    const APPLY_TICK = 60;

    /** @var resource|null */
    private $remoteApplyWorker;

    /** @var resource|null */
    private $remoteSnapinWorker;

    /**
     * Whether a worker runs even when no pick is due, to remove what a stopped
     * worker left. Set at the start of the service and after a worker for a
     * due pick ended badly.
     *
     * @var bool
     */
    private $_remoteSnapinSweep = true;

    /** @var bool Whether a pick was due when the worker started. */
    private $_remoteSnapinDue = false;

    /** @var int */
    private $_nextApplyTick = 0;

    /** Run metadata pulls independently of the image and file passes. */
    public function serviceRun()
    {
        $this->_remoteApply();
        $this->_remoteSnapinPick();
        parent::serviceRun();
    }

    /**
     * Looks for a due scheduled Apply between two passes too. A pass is
     * SYNCREPSLEEPTIME apart, 10 minutes by default, and a schedule can be
     * every 5 minutes.
     *
     * A storage node never looks: it would open a connection to the main
     * server's database every minute for nothing (forum 18345).
     *
     * @param \DateTime $nextrun When the next pass is due.
     *
     * @return void
     */
    protected function waitUntilDue($nextrun)
    {
        parent::waitUntilDue($nextrun);
        if (time() < $this->_nextApplyTick || NodeWrites::active()) {
            return;
        }
        // The wait released the database connection; the look needs it.
        $this->waitDbReady();
        $this->_remoteApply();
        $this->_remoteSnapinPick();
        $this->releaseDbWhileIdle();
    }

    private function _remoteSnapinPick(): void
    {
        $status = is_resource($this->remoteSnapinWorker) ? proc_get_status($this->remoteSnapinWorker) : null;
        if ($status && !$status['running']) {
            proc_close($this->remoteSnapinWorker);
            $this->remoteSnapinWorker = null;
            $this->_remoteSnapinSweep = $this->_remoteSnapinDue && $status['exitcode'] !== 0;
        }
        try {
            $entry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
            $script = $entry === false ? '' : dirname($entry) . '/snapinpick.php';
            if ($this->remoteSnapinWorker === null && basename((string)$entry) === 'FOGSyncReplicator'
                && is_file($script) && !is_link($script)
                && (int)self::getSetting('SYNCREPLICATORGLOBALENABLED') > 0
                && self::isMainServer()
                && (($this->_remoteSnapinDue = RemoteSnapinPick::hasDue()) || $this->_remoteSnapinSweep)
            ) {
                $worker = proc_open([PHP_BINARY, $script], [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ], $pipes);
                $this->remoteSnapinWorker = is_resource($worker) ? $worker : null;
                $this->_remoteSnapinSweep = false;
            }
        } catch (\Throwable $error) {
            self::wlog(_('Could not start the remote snapin worker.'), FOG_LOG_DIR . DS . 'fogsyncreplicator.log');
        }
    }

    /** Starts the scheduled Apply worker when a schedule is due and no worker runs. */
    private function _remoteApply(): void
    {
        $this->_nextApplyTick = time() + self::APPLY_TICK;
        if (is_resource($this->remoteApplyWorker) && !proc_get_status($this->remoteApplyWorker)['running']) {
            proc_close($this->remoteApplyWorker);
            $this->remoteApplyWorker = null;
        }
        try {
            $entry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
            $script = $entry === false ? '' : dirname($entry) . '/remoteapply.php';
            if ($this->remoteApplyWorker === null && basename((string)$entry) === 'FOGSyncReplicator'
                && is_file($script) && !is_link($script)
                && (int)self::getSetting('SYNCREPLICATORGLOBALENABLED') > 0
                && self::isMainServer() && RemoteApplySchedule::hasDue()
            ) {
                $descriptors = array_fill(0, 3, ['file', '/dev/null', 'w']);
                $descriptors[0] = ['file', '/dev/null', 'r'];
                $worker = proc_open([PHP_BINARY, $script], $descriptors, $pipes);
                $this->remoteApplyWorker = is_resource($worker) ? $worker : null;
            }
        } catch (\Throwable $error) {
            self::wlog(_('Could not start the scheduled Remote FOG Apply worker.'), FOG_LOG_DIR . DS . 'fogsyncreplicator.log');
        }
    }
    /**
     * Everything that differs from the other replicators.
     *
     * @return array
     */
    protected function descriptor()
    {
        return [
            'prefix' => 'SYNCREPLICATOR',
            'log' => 'fogsyncreplicator.log',
            'dev' => '/dev/tty5',
            'route' => 'syncpath',
            'assocRoute' => 'syncpathassociation',
            'assocField' => 'syncpathID',
            'model' => 'SyncPath',
            'nodesInEveryGroup' => true,
            'deleteField' => 'deleteOnTarget',
            // The two built-in items are the script trees. The FOG server
            // serves them from the script store, so nothing copies them.
            'skipItem' => function ($id) {
                return (new SyncPath((int)$id))->isBuiltIn();
            },
            'enabledSetting' => 'SYNCREPLICATORSYNCPATHSENABLED',
            'msg' => [
                'kindOff' => _('Sync item replication is turned off.'),
                'disabled' => _(' * Sync path replication is globally disabled'),
                'starting' => _('Starting Sync Path Replication'),
                'kind' => _('sync path replication'),
                'none' => _('There are no sync paths available!'),
                'associate' => _('sync paths to a storage group'),
                'notSyncing' => _('Not syncing Sync Path'),
                'notAssociated' => _('This group is not associated with any sync path. It copies its own files to its nodes only.')
            ]
        ];
    }
    /**
     * The passes of one cycle: the sync paths, the snapins, then the images
     * (#2336). The long image compares come last so they never delay the
     * scripts or the snapins.
     *
     * Only the first descriptor's service-level keys count: one switch
     * (SYNCREPLICATORGLOBALENABLED), one schedule and one log. Each pass also
     * has a kind switch (enabledSetting), read when the pass starts. A pass
     * entry after the first carries only the keys a pass reads: no prefix, log or
     * dev, no msg.disabled, and no msg.notAssociated unless the pass sets
     * nodesInEveryGroup.
     *
     * @return array
     */
    protected function descriptors()
    {
        return [
            $this->descriptor(),
            [
                'route' => 'snapin',
                'assocRoute' => 'snapingroupassociation',
                'assocField' => 'snapinID',
                'model' => 'Snapin',
                // A snapin group takes the plain "associate" branch, so
                // every group copies only the snapins it is associated
                // with, and a target-only file is always deleted.
                'nodesInEveryGroup' => false,
                'deleteField' => null,
                'enabledSetting' => 'SYNCREPLICATORSNAPINSENABLED',
                'msg' => [
                    'kindOff' => _('Snapin replication is turned off.'),
                    'starting' => _('Starting Snapin Replication'),
                    'kind' => _('snapin replication'),
                    'none' => _('There are no snapins available!'),
                    'associate' => _('snapins to a storage group'),
                    'notSyncing' => _('Not syncing Snapin')
                ]
            ],
            [
                'route' => 'image',
                'assocRoute' => 'imageassociation',
                'assocField' => 'imageID',
                'model' => 'Image',
                // An image is copied from the group that holds the newest
                // copy, else from its primary group (#2961).
                'isSource' => 'isReplicationSource',
                // An image group takes the plain "associate" branch, like a
                // snapin, and a target-only file is always deleted.
                'nodesInEveryGroup' => false,
                'deleteField' => null,
                'enabledSetting' => 'SYNCREPLICATORIMAGESENABLED',
                // The image transfer logs keep the name admins and the KB
                // know, fogreplicator.<image>.transfer.<node>.log.
                'transferLog' => self::IMAGE_TRANSFER_LOG,
                'msg' => [
                    'kindOff' => _('Image replication is turned off.'),
                    'starting' => _('Starting Image Replication'),
                    'kind' => _('image replication'),
                    'none' => _('There are no images available!'),
                    'associate' => _('images to a storage group'),
                    'notSyncing' => _('Not syncing Image')
                ]
            ]
        ];
    }
}
