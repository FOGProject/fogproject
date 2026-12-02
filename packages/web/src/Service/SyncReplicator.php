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

/**
 * Sync path replicator service.
 *
 * The sequence lives in FOGReplicator, shared with ImageReplicator and
 * SnapinReplicator. All that is here is what genuinely differs.
 *
 * A sync path is a directory under a node's ftppath (the post-download and
 * post-init scripts, #2322) or its snapinpath (ssl/CA, #2336), as its base
 * says. It replicates like an image: from the master of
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
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'SYNCREPSLEEPTIME';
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
            'extraPaths' => [],
            'nodesInEveryGroup' => true,
            'deleteField' => 'deleteOnTarget',
            'msg' => [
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
}
