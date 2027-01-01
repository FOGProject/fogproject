<?php
/**
 * The database writes a storage node asks of the main server (#2988).
 *
 * PHP version 7.4+
 *
 * @category NodeReportOps
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Agent\Snapins;
use FOG\Agent\SoftwareCache;
use FOG\Base\FOGBase;
use FOG\Base\SmbiosIdentity;
use FOG\Boot\SecureBootState;
use FOG\Items\Architecture;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Inventory;
use FOG\Items\Ipxe;
use FOG\Items\MulticastSession;
use FOG\Items\Snapin;
use FOG\Items\SnapinTask;
use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Items\TaskType;
use FOG\Managers\FileHashManager;
use FOG\Managers\HostManager;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\SyncStateManager;
use FOG\Router\Route;
use FOG\Service\FileHashCache;
use FOG\Service\FOGService;
use FOG\Service\ImageVerify;
use FOG\Service\MulticastSessionWrites;
use FOG\TaskHandling\BootToken;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageMoveJob;
use FOG\Util\ImagingEngine;
use FOG\Util\SyncNow;

/**
 * The operations of NodeReportEndpoint that replace a storage node's own
 * database writes (ADR 0062). The account of a node holds SELECT only. Each
 * operation is accepted only for rows that the signing key may write; N is the
 * set of node records the key is bound to.
 *
 * The target rule, for a row about node T (and the item it is about, when
 * there is one): T is in N, or a node of N is the enabled master of a group
 * that holds T, or T is the enabled master of a group the item belongs to and
 * a node of N is the enabled master of another group of the item. The last
 * part is the group pass of the replicator.
 *
 *  - verify{due,repairing}: the mark of an image on a node T whose files the
 *    replicator changes (target rule, the item is the image). repairing
 *    takes a boolean count: false counts no attempt (IMAGEVERIFYREPAIR off).
 *    Without it the mark counts. It also takes a boolean ended: false says
 *    that the last copy was interrupted, so a mark on an open repair is no
 *    new attempt (#4439). Without it the last copy ended by itself.
 *  - verify{refused,unrefused}: why the replicator does not copy an image to a
 *    node T, and that nothing stops it any more (the same rule, #3834). The
 *    node sends a code of Image::refusalText(), and the text is made here. A
 *    confirmed copy keeps its row, and so does one that a check found bad: its
 *    reason goes to imageCopyWaits (#4338).
 *  - verify{waiting,unwaiting}: that the newest copy of an image waits for a
 *    node T, and that it does not wait any more (the same rule, #4190). The
 *    node sends a code of ImageCopyWaitManager::reasonText().
 *  - verify{record,scheduled,demote,clearRequested}: what a node read from its
 *    own files, so nodes of N only.
 *  - verify{inherit}: that a node of N uses the files of its master (#4248).
 *    The master must be that of its own storage group. The node sends ids, a
 *    generation, a duration and a time. The main server reads both rows and
 *    decides (ImageVerificationManager::takeVerified()).
 *  - hashStore(rows): fileHashes rows of a node T (target rule with no item).
 *  - hashForget(node, pathHash, kind, item): one of those rows (target rule).
 *    kind and item are optional. For the last part of the rule the stored
 *    path must also be one of the item.
 *  - syncState(kind, item, node, state, message): a syncStates row (target
 *    rule, the item is the sync path or the snapin).
 *  - cacheNode{record,restamp}: a softwareCacheNodes row of a node of N.
 *  - syncCycle(column, nodeIDs): a stamp on nodes of N only.
 *  - mcClaim, mcRelease, mcState, mcStats, mcCancel, mcComplete: a multicast
 *    session whose sender node is in N, or that has no sender and is pinned to
 *    a node of N. A session with no sender and no pin is taken by mcClaim
 *    only. mcClaim is the conditional UPDATE of
 *    MulticastSession::claimSender(); mcCancel and mcComplete run
 *    MulticastSession::cancel() and complete() on the main server, with the
 *    task, task log and association changes they make.
 *
 *  - snapinStart(task): the snapin task is queued or in progress and a group
 *    of its snapin holds a node of N. The main server runs
 *    Snapins::markInProgress(). A refusal carries `ended` when the run has
 *    ended (#3447); an older node ignores it.
 *  - taskBind(task, node): node is in N and enabled; the task is active and
 *    its image, or the group it names, holds the node's group. It sets the
 *    node and the group of the task.
 *  - bootArm(task, ip, newBoot, who): TaskBootArm::arm() for an active task
 *    that names a node of N or is bindable to an enabled node of N. The
 *    answer carries the result word `arm`. No secret is minted or sent.
 *  - hostBoot(host, arch, sbstate): the architecture name and the Secure Boot
 *    word of an iPXE boot, each checked against its enum. The main server
 *    stamps the time. The host must exist.
 *  - ipxeLog(host, product, manufacturer, file, version): the iPXE product
 *    record that boot.php keeps. Strings of at most 255 printable bytes. The
 *    main server takes the MAC from the host (host 0 records none).
 *  - hostMok(host, cert): the mok-pending record of a host. cert is a SHA-256
 *    fingerprint in its canonical form. The main server stamps the time, and
 *    never replaces a record that confirms the same certificate.
 *  - hostIdentity(host, create, values): the firmware identity of a host
 *    (sysuuid, sysserial, mbserial, caseasset, memserials). The values must
 *    pass SmbiosIdentity::storable() unchanged. create makes the inventory
 *    row of a host that has none; otherwise the row must exist, and a serial
 *    or the asset tag only fills a gap. A serial equal to the stored one is
 *    no write: it shows that the UUID and memserials may be replaced (#4585).
 *    An equal UUID is no write either: it shows that a gap may be filled.
 *  - bootToken(type, image, node, mac, who, mc, ip): BootToken::issue() for
 *    a hostless deploy (type 1) or multicast join (type 8, with the session
 *    mc). The node is enabled and in a group that holds a node of N, and the
 *    image is in that group (the session is of that group and image). The
 *    main server mints the token. The answer carries only `token`, the raw
 *    value the menu puts on the kernel line; the main server keeps sha256.
 *    The product key change of the menu is not an operation: it needs an
 *    account that only the main server can check.
 *  - shares(shares): the full list of the shares that root marked on the
 *    machine of the key (#3818, ADR 0068). It names no node: the rows are
 *    those of the records that the key is bound to. NodeShares::parse()
 *    checks the list, of at most 100 shares. The answer carries `wishes`,
 *    what an administrator asked for: name, on or off, and the rev.
 *  - syncNow{take,report,due}: the requests to copy a sync item now (#3848).
 *    A node cannot read their table. SyncNow does the work.
 *    take(nodes): the active requests whose source node is one of `nodes`,
 *    all of N. The answer carries `rows`.
 *    report(row, state, message): the new state of one request. Its source
 *    node is in N, and the target rule holds for its node and item.
 *    due(nodes): the sync items that `nodes`, all of N, must hash in full
 *    now. The answer carries `folders`: the item and its folder, no more.
 *  - sshHostKeys(keys): the public SSH host keys of the machine of the key
 *    (#3995, ADR 0070). It names no node: they go to the records of N.
 *    NodeSshHostKeys::parse() checks the list.
 *
 * Each operation checks its fields. A field it does not know is refused.
 *
 * @category NodeReportOps
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeReportOps extends FOGBase
{
    /**
     * The most rows of one hashStore.
     *
     * @var int
     */
    const MAX_HASH_ROWS = 500;
    /**
     * The item kinds and the group association each one has.
     *
     * @var array
     */
    const ITEMS = [
        'image' => ['imageGroupAssoc', 'igaImageID', 'igaStorageGroupID'],
        'syncpath' => ['syncPathGroupAssoc', 'spgaSyncPathID', 'spgaStorageGroupID'],
        'snapin' => ['snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID'],
    ];

    /**
     * Runs one operation of this class.
     *
     * @param array  $op          The operation.
     * @param int[]  $nodes       N.
     * @param string $fingerprint The node key that signed the request.
     *
     * @return array|null The result, or null when the name is not one of ours
     */
    public static function run(array $op, array $nodes, string $fingerprint = ''): ?array
    {
        switch ((string)($op['op'] ?? '')) {
            case 'verify':
                return self::_verify($op, $nodes);
            case 'hashStore':
                return self::_hashStore($op, $nodes);
            case 'hashForget':
                return self::_hashForget($op, $nodes);
            case 'syncState':
                return self::_syncState($op, $nodes);
            case 'cacheNode':
                return self::_cacheNode($op, $nodes);
            case 'syncCycle':
                return self::_syncCycle($op, $nodes);
            case 'mcClaim':
                return self::_mcClaim($op, $nodes);
            case 'mcRelease':
                return self::_mcRelease($op, $nodes);
            case 'mcState':
                return self::_mcState($op, $nodes);
            case 'mcStats':
                return self::_mcStats($op, $nodes);
            case 'mcCancel':
                return self::_mcEnd($op, $nodes, false);
            case 'mcComplete':
                return self::_mcEnd($op, $nodes, true);
            case 'snapinTransferCheck':
                $token = $op['token'] ?? null;
                if (!self::_only($op, ['op', 'token']) || !is_string($token)) {
                    return self::no();
                }
                return self::yes(false, ['grant' => SnapinTransfer::check($token, array_map('intval', $nodes))]);
            case 'transferCheck':
                return self::_transferCheck($op, $nodes);
            case 'nodeCreds':
                // The secrets a node needs, now that it reads views (#2998).
                return NodeCreds::run($op, $nodes);
            case 'snapinStart':
                return self::_snapinStart($op, $nodes);
            case 'taskBind':
                return self::_taskBind($op, $nodes);
            case 'bootArm':
                return self::_bootArm($op, $nodes);
            case 'hostBoot':
                return self::_hostBoot($op);
            case 'ipxeLog':
                return self::_ipxeLog($op);
            case 'hostMok':
                return self::_hostMok($op);
            case 'hostIdentity':
                return self::_hostIdentity($op);
            case 'bootToken':
                return self::_bootToken($op, $nodes);
            case 'shares':
                return self::_shares($op, $nodes);
            case 'syncNow':
                return self::_syncNow($op, $nodes);
            case 'archiveMove':
                return self::_archiveMove($op, $nodes);
            case 'sshHostKeys':
                return self::_only($op, ['op', 'keys'])
                    && NodeSshHostKeys::store($nodes, $fingerprint, $op['keys'] ?? null)
                    ? self::yes(true)
                    : self::no();
        }
        return null;
    }

    /** The signed owner can obtain an assignment or report its outcome. */
    private static function _archiveMove(array $op, array $nodes): array
    {
        $kind = $op['kind'] ?? null;
        if ('take' === $kind) {
            $asked = self::_nodeIDs($op['nodes'] ?? null);
            return self::_only($op, ['op', 'kind', 'nodes']) && $asked && !array_diff($asked, $nodes)
                ? self::yes(false, ['work' => ImageMoveJob::archiveTake($asked)]) : self::no();
        }
        $id = self::int($op['id'] ?? null, 1);
        $revision = self::int($op['revision'] ?? null, 1);
        $outcome = $op['outcome'] ?? null;
        $reason = $op['reason'] ?? '';
        if ('report' !== $kind || !self::_only($op, ['op', 'kind', 'id', 'revision', 'outcome', 'reason'])
            || null === $id || null === $revision || !is_string($outcome) || !is_string($reason)
            || strlen($reason) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $reason)
        ) {
            return self::no();
        }
        return ImageMoveJob::archiveReport($id, $revision, $outcome, $nodes, $reason) ? self::yes(true) : self::no();
    }

    /**
     * Operation syncNow: the Sync now requests of the machine of the key.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _syncNow(array $op, array $nodes): array
    {
        $kind = $op['kind'] ?? null;
        if ('report' === $kind) {
            return self::_syncNowReport($op, $nodes);
        }
        $asked = self::_nodeIDs($op['nodes'] ?? null);
        if (!in_array($kind, ['take', 'due'], true) || !self::_only($op, ['op', 'kind', 'nodes'])
            || !$asked || count(array_diff($asked, $nodes)) > 0
        ) {
            return self::no();
        }
        return 'take' === $kind
            ? self::yes(false, ['rows' => SyncNow::take($asked)])
            : self::yes(false, ['folders' => SyncNow::due($asked)]);
    }

    /**
     * Operation syncNow, kind report.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _syncNowReport(array $op, array $nodes): array
    {
        $id = self::int($op['row'] ?? null, 1);
        $state = $op['state'] ?? null;
        $message = $op['message'] ?? null;
        if (!self::_only($op, ['op', 'kind', 'row', 'state', 'message']) || null === $id
            || !is_string($state) || !is_string($message) || strlen($message) > 4096
        ) {
            return self::no();
        }
        $row = SyncNow::row($id);
        if (null === $row || !in_array($row['source'], $nodes, true)
            || !self::_mayTarget($nodes, $row['node'], 'syncpath', $row['item'])
            || !SyncNow::report($id, $nodes, $state, $message)
        ) {
            return self::no();
        }
        return self::yes(true);
    }

    /**
     * Operation shares: NodeShares::store() for the machine of the key. A
     * request can name fewer records than the key is bound to, but the home
     * record is the lowest of them all.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _shares(array $op, array $nodes): array
    {
        $wishes = self::_only($op, ['op', 'shares'])
            ? NodeShares::store(NodeIdentity::sameKey($nodes), $op['shares'] ?? null)
            : null;
        return null === $wishes ? self::no() : self::yes(true, ['wishes' => $wishes]);
    }

    /**
     * The task states in which a task is active: queued, checked in and
     * in progress.
     *
     * @return int[]
     */
    private static function _activeStates(): array
    {
        return array_map(
            'intval',
            array_merge((array)self::getQueuedStates(), [self::getProgressState()])
        );
    }

    /**
     * The storage groups a task may be bound to: the groups of its image,
     * and the group it names already. Null when there is no such task or it
     * is not active.
     *
     * @param int $task The task.
     *
     * @return array|null [int[] groups, int|null the node the task names]
     */
    private static function _taskGroups(int $task): ?array
    {
        $db = self::$DB->link();
        $st = $db->prepare(
            'SELECT t.`taskStateID`, t.`taskNFSGroupID`, t.`taskNFSMemberID`,'
            . ' IF(t.`taskImageID` > 0, t.`taskImageID`, h.`hostImage`) AS `image`'
            . ' FROM `tasks` t LEFT JOIN `hosts` h ON h.`hostID` = t.`taskHostID`'
            . ' WHERE t.`taskID` = ?'
        );
        $st->execute([$task]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $row || !in_array((int)$row['taskStateID'], self::_activeStates(), true)) {
            return null;
        }
        $groups = [];
        if ((int)$row['taskNFSGroupID'] > 0) {
            $groups[] = (int)$row['taskNFSGroupID'];
        }
        if ((int)$row['image'] > 0) {
            $st = $db->prepare('SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = ?');
            $st->execute([(int)$row['image']]);
            $groups = array_merge($groups, array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN)));
            $st->closeCursor();
        }
        return [
            array_values(array_unique($groups)),
            (int)$row['taskNFSMemberID'] > 0 ? (int)$row['taskNFSMemberID'] : null,
        ];
    }

    /**
     * The groups of the enabled nodes of N.
     *
     * @param int[] $nodes N.
     *
     * @return int[]
     */
    private static function _enabledGroups(array $nodes): array
    {
        $marks = implode(',', array_fill(0, count($nodes), '?'));
        $st = self::$DB->link()->prepare(
            'SELECT DISTINCT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` IN (' . $marks . ')'
            . " AND `ngmIsEnabled` = '1'"
        );
        $st->execute(array_values($nodes));
        $out = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        return $out;
    }

    /**
     * Operation snapinStart: the snapin task that a node starts to serve
     * moves to in progress, as Snapins::markInProgress() moves it. Accepted
     * only when the snapin task is queued or in progress and a group of the
     * snapin holds a node of N.
     *
     * A node of N that holds the snapin also learns that the run has ended:
     * the refusal carries `ended`, and the node then sends no file (#3447).
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _snapinStart(array $op, array $nodes): array
    {
        $id = self::int($op['task'] ?? null, 1);
        if (!self::_only($op, ['op', 'task']) || null === $id) {
            return self::no();
        }
        $db = self::$DB->link();
        $st = $db->prepare(
            'SELECT `stState`, `stSnapinID`, `sjHostID` FROM `snapinTasks`'
            . ' JOIN `snapinJobs` ON `sjID` = `stJobID` WHERE `stID` = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $row) {
            return self::no();
        }
        $marks = implode(',', array_fill(0, count($nodes), '?'));
        $st = $db->prepare(
            'SELECT 1 FROM `snapinGroupAssoc` JOIN `nfsGroupMembers`'
            . ' ON `ngmGroupID` = `sgaStorageGroupID` WHERE `sgaSnapinID` = ?'
            . ' AND `ngmID` IN (' . $marks . ') LIMIT 1'
        );
        $st->execute(array_merge([(int)$row['stSnapinID']], array_values($nodes)));
        $held = $st->fetchColumn();
        $st->closeCursor();
        if (false === $held) {
            return self::no();
        }
        // False also when the task, its job or the host task ended since the
        // read above.
        $marked = in_array((int)$row['stState'], self::_activeStates(), true)
            ? Snapins::markInProgress(new Host((int)$row['sjHostID']), new SnapinTask($id))
            : false;
        return false === $marked
            ? self::no('the run has ended') + ['ended' => true]
            : self::_wrote($marked ? 1 : false);
    }

    /**
     * Operation taskBind: the task names the node that renders its boot menu,
     * and that node's group. The node is one of N and enabled, the task is
     * active, and the node's group is a group of the task's image or the group
     * the task names already.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _taskBind(array $op, array $nodes): array
    {
        $task = self::int($op['task'] ?? null, 1);
        $node = self::int($op['node'] ?? null, 1);
        if (!self::_only($op, ['op', 'task', 'node']) || null === $task || null === $node
            || !in_array($node, $nodes, true)
        ) {
            return self::no();
        }
        $db = self::$DB->link();
        $st = $db->prepare("SELECT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` = ? AND `ngmIsEnabled` = '1'");
        $st->execute([$node]);
        $group = $st->fetchColumn();
        $st->closeCursor();
        $known = self::_taskGroups($task);
        if (false === $group || null === $known || !in_array((int)$group, $known[0], true)) {
            return self::no();
        }
        $marks = implode(',', array_fill(0, count(self::_activeStates()), '?'));
        $st = $db->prepare(
            'UPDATE `tasks` SET `taskNFSMemberID` = ?, `taskNFSGroupID` = ?'
            . ' WHERE `taskID` = ? AND `taskStateID` IN (' . $marks . ')'
            . ' AND (`taskCapturePathID` IS NULL OR (`taskNFSMemberID` = ? AND `taskNFSGroupID` = ?))'
        );
        $ok = $st->execute(array_merge([$node, (int)$group, $task], self::_activeStates(), [$node, (int)$group]));
        // A task already bound to this node and group matches no changed row.
        return self::_wrote($ok ? $st->rowCount() : false);
    }

    /**
     * Operation bootArm: TaskBootArm::arm() for a task of the key. The
     * node sends the task, the address that booted it, whether it is a new
     * boot and the host name for the log. The main server writes the three
     * boot columns and answers the result word. The main server mints and
     * releases no secret here. The task must be active, and it must name a
     * node of N or be bindable to an enabled node of N (the rule of taskBind).
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array arm is the result word of TaskBootArm::arm()
     */
    private static function _bootArm(array $op, array $nodes): array
    {
        $task = self::int($op['task'] ?? null, 1);
        $ip = $op['ip'] ?? null;
        $who = $op['who'] ?? '';
        $new = $op['newBoot'] ?? null;
        if (!self::_only($op, ['op', 'task', 'ip', 'newBoot', 'who']) || null === $task
            || !is_string($ip) || '' === $ip || false === filter_var($ip, FILTER_VALIDATE_IP)
            || !is_string($who) || strlen($who) > 64 || !is_bool($new)
        ) {
            return self::no();
        }
        $known = self::_taskGroups($task);
        if (null === $known
            || !(in_array($known[1], $nodes, true)
                || count(array_intersect($known[0], self::_enabledGroups($nodes))) > 0)
        ) {
            return self::no();
        }
        $arm = TaskBootArm::arm($task, $ip, $new, $who);
        return 'skipped' === $arm
            ? self::no('the task was not armed')
            : self::yes(in_array($arm, ['owned', 'rearmed'], true), ['arm' => $arm]);
    }

    /**
     * Operation hostBoot: the two facts an iPXE boot reports about the host,
     * its architecture and its Secure Boot state. The values only are
     * checked, against the enums the boot menu accepts, and the time is the
     * main server's. The host must exist. Both are advisory (ADR 0029).
     *
     * @param array $op The operation.
     *
     * @return array
     */
    private static function _hostBoot(array $op): array
    {
        $id = self::int($op['host'] ?? null, 1);
        $arch = $op['arch'] ?? null;
        $state = $op['sbstate'] ?? null;
        if (!self::_only($op, ['op', 'host', 'arch', 'sbstate']) || null === $id
            || (null === $arch && null === $state)
            || (null !== $arch && !in_array($arch, ['i386', 'x86_64', 'arm64'], true))
            || (null !== $state && (!is_string($state) || SecureBootState::UNKNOWN === $state || !SecureBootState::isKnown($state)))
        ) {
            return self::no();
        }
        $st = self::$DB->link()->prepare('SELECT `hostArchID` FROM `hosts` WHERE `hostID` = ?');
        $st->execute([$id]);
        $current = $st->fetchColumn();
        $st->closeCursor();
        if (false === $current) {
            return self::no();
        }
        $set = [];
        if (null !== $arch) {
            $archID = Architecture::idFromName($arch);
            if ($archID < 1) {
                return self::no();
            }
            if ($archID !== (int)$current) {
                $set['archID'] = $archID;
            }
        }
        if (null !== $state) {
            $set['sbstate'] = $state;
            $set['sbstatetime'] = self::niceDate()->format('Y-m-d H:i:s');
        }
        if ([] === $set) {
            return self::yes(false);
        }
        return (new HostManager())->update(['id' => $id], '', $set)
            ? self::yes(true)
            : self::no('the write failed');
    }

    /**
     * Operation ipxeLog: the iPXE product record of a boot. The values are
     * checked for length and control bytes only, as they are free text from
     * the firmware. The MAC is the one of the host; the node sends no MAC.
     *
     * @param array $op The operation.
     *
     * @return array
     */
    private static function _ipxeLog(array $op): array
    {
        $host = self::int($op['host'] ?? null, 0);
        if (!self::_only($op, ['op', 'host', 'product', 'manufacturer', 'file', 'version']) || null === $host) {
            return self::no();
        }
        $f = [];
        foreach (['product', 'manufacturer', 'file', 'version'] as $key) {
            $v = $op[$key] ?? null;
            if (!is_string($v) || 1 !== preg_match('/^[^\x00-\x1f\x7f]{0,255}$/', $v)) {
                return self::no();
            }
            $f[$key] = $v;
        }
        $mac = '';
        if ($host > 0) {
            $Host = new Host($host);
            if (!$Host->isValid()) {
                return self::no();
            }
            $mac = $Host->get('mac')->__toString();
        }
        $ids = Route::getIds('ipxe', ['file' => $f['file'], 'product' => $f['product'], 'manufacturer' => $f['manufacturer'], 'mac' => $mac]);
        $id = count($ids ?: []) ? max($ids) : 0;
        $saved = (new Ipxe($id))
            ->set('product', $f['product'])
            ->set('manufacturer', $f['manufacturer'])
            ->set('mac', $mac)
            ->set('success', 1)
            ->set('failure', 0)
            ->set('file', $f['file'])
            ->set('version', $f['version'])
            ->save();
        return $saved ? self::yes(true) : self::no('the write failed');
    }

    /**
     * Operation hostMok: the mok-pending record of a host that opened
     * MokManager. The certificate is a canonical SHA-256 fingerprint, and the
     * time is the main server's. A record that already confirms this
     * certificate is left alone, as the menu leaves it alone.
     *
     * @param array $op The operation.
     *
     * @return array
     */
    private static function _hostMok(array $op): array
    {
        $id = self::int($op['host'] ?? null, 1);
        $cert = $op['cert'] ?? null;
        if (!self::_only($op, ['op', 'host', 'cert']) || null === $id
            || !is_string($cert) || '' === SecureBootState::normalizeFingerprint($cert)
            || SecureBootState::normalizeFingerprint($cert) !== $cert
        ) {
            return self::no();
        }
        $Host = new Host($id);
        if (!$Host->isValid()) {
            return self::no();
        }
        if (SecureBootState::FRESH === SecureBootState::enrollmentFreshness($Host->get('sbenrollcert'), $cert)
            && 'mok-pending' !== (string)$Host->get('sbenrollvia')
        ) {
            return self::yes(false);
        }
        return (new HostManager())->update(
            ['id' => $id],
            '',
            [
                'sbenrolled' => self::niceDate()->format('Y-m-d H:i:s'),
                'sbenrollvia' => 'mok-pending',
                'sbenrollcert' => $cert,
            ]
        ) ? self::yes(true) : self::no('the write failed');
    }

    /**
     * Operation hostIdentity: the firmware identity of a booting host, into
     * its inventory row. Every value must pass SmbiosIdentity::storable()
     * unchanged. With `create` the row is made, and the host must have none.
     * Without it the row must exist, and a serial or the asset tag is written
     * only where the stored one is empty. The UUID and the memory fingerprint
     * replace a usable stored one only when the values hold a serial equal to
     * the stored one, and a gap in a row that names a machine is filled only
     * when the values hold its UUID or serial, as on the main server (#4585). A
     * pending host gets nothing (#4509): the machine that booted has no login.
     *
     * @param array $op The operation.
     *
     * @return array
     */
    private static function _hostIdentity(array $op): array
    {
        $id = self::int($op['host'] ?? null, 1);
        $create = $op['create'] ?? null;
        $values = $op['values'] ?? null;
        if (!self::_only($op, ['op', 'host', 'create', 'values']) || null === $id || !is_bool($create)
            || !is_array($values) || [] === $values
            || count(array_diff(array_keys($values), SmbiosIdentity::FIELDS)) > 0
        ) {
            return self::no();
        }
        $keep = SmbiosIdentity::storable($values);
        ksort($keep);
        $sorted = $values;
        ksort($sorted);
        if ($keep !== $sorted) {
            return self::no();
        }
        $Host = new Host($id);
        if (!$Host->isValid() || $Host->get('pending')) {
            return self::no();
        }
        $Inventory = $Host->get('inventory');
        if ($create) {
            if ($Inventory->isValid()) {
                return self::no();
            }
            $New = (new Inventory())->set('hostID', $id);
            foreach ($values as $field => $value) {
                $New->set($field, $value);
            }
            return $New->save() ? self::yes(true) : self::no('the write failed');
        }
        if (!$Inventory->isValid()) {
            return self::no();
        }
        $known = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $known[$field] = $Inventory->get($field);
        }
        $same = SmbiosIdentity::sameMachine($known, $values);
        $usable = SmbiosIdentity::storable($known);
        $write = [];
        foreach ($values as $field => $value) {
            // The proof for $same, not a write. With null, a usable stored UUID
            // is the reported one, in either byte order.
            if ('sysuuid' === $field
                ? null === $same && isset($usable[$field])
                : in_array($field, SmbiosIdentity::SERIALS, true) && SmbiosIdentity::same($known[$field], $value)
            ) {
                continue;
            }
            if (in_array($field, ['sysserial', 'mbserial', 'caseasset'], true)
                ? '' !== SmbiosIdentity::canonicalize($known[$field])
                : isset($usable[$field]) && true !== $same
            ) {
                return self::no();
            }
            $write[$field] = $value;
        }
        if (false === $same || [] === $write) {
            return self::no();
        }
        return $Inventory->getManager()->update(['hostID' => $id], '', $write)
            ? self::yes(true)
            : self::no('the write failed');
    }

    /**
     * Operation bootToken: BootToken::issue() for a hostless deploy or join.
     * No task exists yet, so the rule is on what the task would use: the node
     * is enabled and its group holds a node of N, and the image is in that
     * group. A WIM image is refused (#3576). A join names its session, which
     * must be of that group and image.
     * The main server mints the token and answers it once; it stores only the
     * hash.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array token is the raw token for the kernel line
     */
    private static function _bootToken(array $op, array $nodes): array
    {
        $type = self::int($op['type'] ?? null, 1);
        $image = self::int($op['image'] ?? null, 1);
        $node = self::int($op['node'] ?? null, 1);
        $mc = self::int($op['mc'] ?? null, 0);
        $mac = $op['mac'] ?? null;
        $who = $op['who'] ?? null;
        $ip = $op['ip'] ?? null;
        if (!self::_only($op, ['op', 'type', 'image', 'node', 'mc', 'mac', 'who', 'ip'])
            || null === $image || null === $node || null === $mc
            || !in_array($type, [1, 8], true) || (8 === $type) !== ($mc > 0)
            || !is_string($mac) || 1 !== preg_match('/^[0-9a-fA-F]{2}([:-][0-9a-fA-F]{2}){5}$/', $mac)
            || !is_string($who) || mb_strlen($who) > 200
            || !is_string($ip) || ('' !== $ip && false === filter_var($ip, FILTER_VALIDATE_IP))
        ) {
            return self::no();
        }
        $db = self::$DB->link();
        $st = $db->prepare("SELECT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` = ? AND `ngmIsEnabled` = '1'");
        $st->execute([$node]);
        $group = $st->fetchColumn();
        $st->closeCursor();
        if (false === $group || !in_array((int)$group, self::_enabledGroups($nodes), true)) {
            return self::no();
        }
        $st = $db->prepare('SELECT 1 FROM `imageGroupAssoc` WHERE `igaImageID` = ? AND `igaStorageGroupID` = ? LIMIT 1');
        $st->execute([$image, (int)$group]);
        $held = $st->fetchColumn();
        $st->closeCursor();
        if (false === $held) {
            return self::no();
        }
        $Session = null;
        if ($mc > 0) {
            $st = $db->prepare('SELECT `msImage`, `msNFSGroupID` FROM `multicastSessions` WHERE `msID` = ?');
            $st->execute([$mc]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            $st->closeCursor();
            if (false === $row || (int)$row['msImage'] !== $image || (int)$row['msNFSGroupID'] !== (int)$group) {
                return self::no();
            }
            $Session = new MulticastSession($mc);
        }
        $Image = new Image($image);
        $Node = new StorageNode($node);
        if (!$Image->isValid() || !$Node->isValid() || (null !== $Session && !$Session->isValid())) {
            return self::no();
        }
        // The boot menu of a node starts no WIM deploy, so no node asks for
        // one. Task::save() lets a new hostless one through (#3576).
        if (ImagingEngine::WIM === $Image->get('engine')) {
            return self::no();
        }
        $raw = BootToken::issue(new TaskType($type), $Image, $Node, $mac, $who, $Session, $ip);
        return is_string($raw) ? self::yes(true, ['token' => $raw]) : self::no('the task was not saved');
    }

    /**
     * Operation transferCheck{token, image}: does an image transfer grant
     * (ADR 0055) that a node serves still pass? A node reads no token, user
     * or role table (#2998), so the main server runs the check of
     * content.php (ContentEndpoint::transferPasses()) and answers
     * allowed true or false. The grant must exist, be unexpired, be for the
     * image, and name a record of N as its serving node. Anything else is
     * allowed false. The answer holds no scope: the node serves from its own
     * view of the grant row.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _transferCheck(array $op, array $nodes): array
    {
        $token = $op['token'] ?? null;
        $image = self::int($op['image'] ?? null, 1);
        if (!self::_only($op, ['op', 'token', 'image']) || !is_string($token)
            || 1 !== preg_match(ContentEndpoint::TOKEN_PATTERN, $token) || null === $image
        ) {
            return self::no();
        }
        $hash = hash('sha256', $token);
        $rows = ContentToken::rows(
            'SELECT `ctTokenHash`, `ctAPITokenID`, `ctNodeID` FROM `contentTransfers` '
            . 'WHERE `ctTokenHash` = :hash AND `ctImageID` = :image AND `ctExpires` > :now',
            [':hash' => $hash, ':image' => $image, ':now' => (string)self::storageNow()]
        );
        foreach ($rows as $row) {
            if (!hash_equals((string)$row['ctTokenHash'], $hash)
                || !in_array((int)$row['ctNodeID'], array_map('intval', $nodes), true)
            ) {
                continue;
            }
            return self::yes(
                false,
                ['allowed' => ContentEndpoint::transferPasses((int)$row['ctAPITokenID'], $image)]
            );
        }
        return self::yes(false, ['allowed' => false]);
    }

    /**
     * An accepted result.
     *
     * @param bool  $changed Did a row change?
     * @param array $extra   More fields of the result.
     *
     * @return array
     */
    public static function yes($changed, array $extra = []): array
    {
        return ['ok' => true, 'changed' => (bool)$changed] + $extra;
    }

    /**
     * A refused result.
     *
     * @param string $why Why.
     *
     * @return array
     */
    public static function no($why = 'refused'): array
    {
        return ['ok' => false, 'changed' => false, 'error' => (string)$why];
    }

    /**
     * The result of a write: ok only when the write answered success. The
     * managers answer the rows they changed, or false.
     *
     * @param int|false $rows The answer of the write.
     *
     * @return array
     */
    private static function _wrote($rows): array
    {
        return false === $rows ? self::no('the write failed') : self::yes((int)$rows > 0);
    }

    /**
     * An integer field, or null when it is not a whole number in range.
     *
     * @param mixed $v   The value.
     * @param int   $min The smallest.
     *
     * @return int|null
     */
    public static function int($v, $min = 0): ?int
    {
        if (is_string($v) && 1 === preg_match('/^[0-9]{1,18}$/', $v)) {
            $v = (int)$v;
        }
        return is_int($v) && $v >= $min ? $v : null;
    }

    /**
     * The node ids of an operation: whole numbers, at least one.
     *
     * @param mixed $ids The nodeIDs field as sent.
     *
     * @return int[]|null null when it is not a list of node ids
     */
    private static function _nodeIDs($ids): ?array
    {
        if (!is_array($ids) || count($ids) < 1) {
            return null;
        }
        $ints = [];
        foreach ($ids as $id) {
            $ints[] = self::int($id, 1);
        }
        return in_array(null, $ints, true) ? null : $ints;
    }

    /**
     * A datetime field, Y-m-d H:i:s.
     *
     * @param mixed $v The value.
     *
     * @return string|null null when it is not one
     */
    private static function _time($v): ?string
    {
        return is_string($v) && 1 === preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $v)
            ? $v
            : null;
    }

    /**
     * Do the fields of an operation stay inside a list?
     *
     * @param array    $fields The fields as sent.
     * @param string[] $known  The names that are allowed.
     *
     * @return bool
     */
    private static function _only(array $fields, array $known): bool
    {
        return count(array_diff(array_keys($fields), $known)) < 1;
    }

    /**
     * The groups that a node of N is the enabled master of.
     *
     * @param int[] $nodes N.
     *
     * @return int[]
     */
    public static function masteredGroups(array $nodes): array
    {
        $marks = implode(',', array_fill(0, count($nodes), '?'));
        $st = self::$DB->link()->prepare(
            'SELECT DISTINCT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` IN (' . $marks . ')'
            . " AND `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1'"
        );
        $st->execute(array_values($nodes));
        $out = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        return $out;
    }

    /**
     * The target rule: may the key write a row about node T?
     *
     * A replicator reports for a node it copies to: a node of a group it
     * masters, or the master of another group of the item it copies.
     *
     * @param int[]       $nodes  N.
     * @param int         $target T.
     * @param string|null $kind   image, syncpath or snapin; null for no item.
     * @param int         $item   The item.
     *
     * @return bool
     */
    private static function _mayTarget(array $nodes, int $target, ?string $kind = null, int $item = 0): bool
    {
        if ($target < 1) {
            return false;
        }
        if (in_array($target, $nodes, true)) {
            return true;
        }
        $db = self::$DB->link();
        $st = $db->prepare('SELECT `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled` FROM `nfsGroupMembers` WHERE `ngmID` = ?');
        $st->execute([$target]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $row) {
            return false;
        }
        // A node of N is the enabled master of a group that holds T.
        $mastered = self::masteredGroups($nodes);
        if (in_array((int)$row['ngmGroupID'], $mastered, true)) {
            return true;
        }
        // T is the enabled master of a group the item belongs to, and N
        // masters another group of the item.
        if (null === $kind || !isset(self::ITEMS[$kind]) || $item < 1
            || '1' !== (string)$row['ngmIsMasterNode'] || '1' !== (string)$row['ngmIsEnabled']
        ) {
            return false;
        }
        list($table, $itemCol, $groupCol) = self::ITEMS[$kind];
        $st = $db->prepare(
            'SELECT `' . $groupCol . '` FROM `' . $table . '` WHERE `' . $itemCol . '` = ?'
        );
        $st->execute([$item]);
        $groups = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        return in_array((int)$row['ngmGroupID'], $groups, true)
            && [] !== array_intersect($groups, $mastered);
    }

    /**
     * Operation verify.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _verify(array $op, array $nodes): array
    {
        $kind = (string)($op['kind'] ?? '');
        $manager = new ImageVerificationManager();
        if ('scheduled' === $kind) {
            $ints = self::_nodeIDs($op['nodeIDs'] ?? null);
            if (!self::_only($op, ['op', 'kind', 'nodeIDs']) || null === $ints
                || count(array_diff($ints, $nodes)) > 0
            ) {
                return self::no();
            }
            return self::_wrote($manager->markScheduled($ints));
        }
        $image = self::int($op['image'] ?? null, 1);
        $node = self::int($op['node'] ?? null, 1);
        // The replicator marks a copy it changes, or may not change, on
        // another node. Every other kind is what a node read from its own
        // files.
        if (null === $image || null === $node
            || !(in_array($kind, ['due', 'repairing', 'refused', 'unrefused', 'waiting', 'unwaiting'], true)
                ? self::_mayTarget($nodes, $node, 'image', $image)
                : in_array($node, $nodes, true))
        ) {
            return self::no();
        }
        switch ($kind) {
            case 'record':
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'values', 'unless'])
                    || !is_array($op['values'] ?? null)
                ) {
                    return self::no();
                }
                $values = self::_verifyValues($op['values']);
                $unless = $op['unless'] ?? null;
                if (null === $values || (null !== $unless && null === self::_time($unless))) {
                    return self::no();
                }
                $before = $manager->currentRow($image, $node);
                $wrote = $manager->record($image, $node, $values, $unless);
                // A result that the repair mark withheld is no event.
                if (false !== $wrote
                    && (null === $unless || !$manager->repairedAfter($image, $node, $unless))
                ) {
                    // The node cannot write the audit row, so the main server
                    // writes it (#3443).
                    list($problems, $items) = ImageIntegrity::decodeFailures($values['failures'] ?? '');
                    ImageVerify::auditResult(
                        $before,
                        $values['state'] ?? '',
                        $values['generation'] ?? 0,
                        $problems,
                        $items[0] ?? null,
                        $image,
                        (string)(new Image($image))->get('name'),
                        $node,
                        (string)(new StorageNode($node))->get('name')
                    );
                }
                return self::_wrote($wrote);
            case 'inherit':
                $master = self::int($op['master'] ?? null, 1);
                $generation = self::int($op['generation'] ?? null);
                $duration = self::int($op['duration'] ?? null);
                $since = self::_time($op['since'] ?? null);
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'master', 'generation', 'duration', 'since'])
                    || null === $master || null === $generation || null === $duration || null === $since
                ) {
                    return self::no();
                }
                // Only from the master of the node's own storage group.
                $st = self::$DB->link()->prepare('SELECT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` = ?');
                $st->execute([$node]);
                $group = $st->fetchColumn();
                $st->closeCursor();
                if (false === $group || $master === $node || $master !== StorageNode::groupMasterID((int)$group)) {
                    return self::no();
                }
                $before = $manager->currentRow($image, $node);
                $wrote = $manager->takeVerified($image, $node, $master, $generation, $duration, $since);
                if ((int)$wrote > 0) {
                    // As for a record: the main server writes the row (#3443).
                    ImageVerify::auditResult(
                        $before,
                        ImageIntegrity::VERIFIED,
                        $generation,
                        0,
                        null,
                        $image,
                        (string)(new Image($image))->get('name'),
                        $node,
                        (string)(new StorageNode($node))->get('name')
                    );
                }
                return self::_wrote($wrote);
            case 'due':
                if (!self::_only($op, ['op', 'kind', 'image', 'node'])) {
                    return self::no();
                }
                return self::_wrote($manager->markDue($image, $node));
            case 'refused':
                // A code, never a text: every viewer of the image reads it.
                // markRefused() leaves a confirmed copy alone.
                $reason = $op['reason'] ?? null;
                $ended = array_key_exists('ended', $op) ? $op['ended'] : true;
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'reason', 'ended'])
                    || !is_string($reason) || null === Image::refusalText($reason, '')
                    || !is_bool($ended)
                ) {
                    return self::no();
                }
                return self::_wrote($manager->markRefused($image, $node, $reason, $ended));
            case 'unrefused':
                if (!self::_only($op, ['op', 'kind', 'image', 'node'])) {
                    return self::no();
                }
                return self::_wrote($manager->clearRefused($image, $node));
            case 'waiting':
                // A code, never a text, as for `refused`.
                $reason = $op['reason'] ?? null;
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'reason'])
                    || !is_string($reason) || null === ImageCopyWaitManager::reasonText($reason)
                ) {
                    return self::no();
                }
                return self::_wrote((new ImageCopyWaitManager())->store($image, $node, $reason));
            case 'unwaiting':
                if (!self::_only($op, ['op', 'kind', 'image', 'node'])) {
                    return self::no();
                }
                return self::_wrote((new ImageCopyWaitManager())->clear($image, $node));
            case 'repairing':
                $generation = $op['generation'] ?? null;
                $generation = null === $generation ? null : self::int($generation);
                $count = array_key_exists('count', $op) ? $op['count'] : true;
                $ended = array_key_exists('ended', $op) ? $op['ended'] : true;
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'generation', 'count', 'ended'])
                    || (null === $generation && null !== ($op['generation'] ?? null))
                    || !is_bool($count)
                    || !is_bool($ended)
                ) {
                    return self::no();
                }
                $repair = (bool)$manager->markRepairing($image, $node, $generation, $count, $ended);
                if ($repair) {
                    // As for a record: the main server writes the row (#3443).
                    FOGService::auditRepairStarted(
                        $image,
                        (string)(new Image($image))->get('name'),
                        $node,
                        (string)(new StorageNode($node))->get('name')
                    );
                }
                return self::yes(true, ['repair' => $repair]);
            case 'demote':
                if (!self::_only($op, ['op', 'kind', 'image', 'node'])) {
                    return self::no();
                }
                return self::_wrote($manager->demoteScheduled($image, $node));
            case 'clearRequested':
                $start = self::_time($op['passStart'] ?? null);
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'passStart']) || null === $start) {
                    return self::no();
                }
                return self::_wrote($manager->clearRequested($image, $node, $start));
        }
        return self::no('unknown operation');
    }

    /**
     * The values of a verify record, checked. Only the friendly names of
     * ImageVerificationManager::COLUMNS pass.
     *
     * @param array $values The values as sent.
     *
     * @return array|null null when one is not well formed
     */
    private static function _verifyValues(array $values): ?array
    {
        if (count($values) < 1 || !self::_only($values, array_keys(ImageVerificationManager::COLUMNS))) {
            return null;
        }
        $out = [];
        foreach ($values as $name => $v) {
            switch ($name) {
                case 'generation':
                case 'lastSuccessGeneration':
                case 'repairAttempts':
                case 'duration':
                    $out[$name] = self::int($v);
                    break;
                case 'requested':
                    $out[$name] = self::int($v);
                    if (null !== $out[$name] && $out[$name] > ImageIntegrity::SCHEDULED) {
                        return null;
                    }
                    break;
                case 'state':
                    $out[$name] = is_string($v) && isset(ImageIntegrity::STATES[$v]) ? $v : null;
                    break;
                case 'lastAttempt':
                case 'lastSuccess':
                case 'readAt':
                case 'repairAt':
                    // A null writes SQL NULL.
                    if (null !== $v && null === self::_time($v)) {
                        return null;
                    }
                    $out[$name] = $v;
                    continue 2;
                case 'failures':
                    // JSON text, or null.
                    if (null !== $v && (!is_string($v) || strlen($v) > 16777215)) {
                        return null;
                    }
                    $out[$name] = $v;
                    continue 2;
                case 'message':
                    if (!is_string($v) || strlen($v) > 4096) {
                        return null;
                    }
                    $out[$name] = $v;
                    continue 2;
            }
            if (null === $out[$name]) {
                return null;
            }
        }
        return $out;
    }

    /**
     * Operation hashStore: fileHashes rows of nodes the key may write for.
     * All rows are checked before one is written.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _hashStore(array $op, array $nodes): array
    {
        $rows = $op['rows'] ?? null;
        if (!self::_only($op, ['op', 'rows']) || !is_array($rows) || count($rows) < 1
            || count($rows) > self::MAX_HASH_ROWS
        ) {
            return self::no();
        }
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !self::_only($row, ['node', 'path', 'size', 'mtime', 'ctime', 'sha256'])) {
                return self::no();
            }
            $node = self::int($row['node'] ?? null, 1);
            $path = $row['path'] ?? null;
            $sha = (string)($row['sha256'] ?? '');
            $size = self::int($row['size'] ?? null);
            $mtime = self::int($row['mtime'] ?? null);
            $ctime = self::int($row['ctime'] ?? null);
            if (null === $node || !is_string($path) || '' === $path || strlen($path) > 4096
                || false !== strpos($path, "\0") || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
                || null === $size || null === $mtime || null === $ctime
                || !self::_mayTarget($nodes, $node)
            ) {
                return self::no();
            }
            $clean[] = [$node, $path, $size, $mtime, $ctime, $sha];
        }
        // The main server's own clock, and the hash of the path it computes.
        $manager = new FileHashManager();
        $now = $manager->storageNow();
        $changed = 0;
        foreach ($clean as $r) {
            $rows = $manager->write($r[0], $r[1], hash('sha256', $r[1]), $r[2], $r[3], $r[4], $r[5], $now);
            if (false === $rows) {
                return self::no('the write failed');
            }
            $changed += $rows;
        }
        return self::_wrote($changed);
    }

    /**
     * Operation hashForget.
     *
     * The node may name the item that the file belongs to (#3443). The
     * replicator needs that for the master of another group of the item. On
     * such a node only a hash of a file of that item may go.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _hashForget(array $op, array $nodes): array
    {
        $node = self::int($op['node'] ?? null, 1);
        $hash = (string)($op['pathHash'] ?? '');
        if (!self::_only($op, ['op', 'node', 'pathHash', 'kind', 'item']) || null === $node
            || 1 !== preg_match('/^[0-9a-f]{64}$/', $hash)
        ) {
            return self::no();
        }
        // Both fields or neither.
        $kind = $op['kind'] ?? null;
        $item = self::int($op['item'] ?? null, 1);
        $named = is_string($kind) && isset(self::ITEMS[$kind]) && null !== $item;
        if (!$named && (isset($op['kind']) || isset($op['item']))) {
            return self::no();
        }
        if (!self::_mayTarget($nodes, $node)
            && !($named
                && self::_mayTarget($nodes, $node, $kind, $item)
                && self::_hashIsOfItem($node, $hash, $kind, $item))
        ) {
            return self::no();
        }
        return self::_wrote((new FileHashManager())->forget($node, $hash));
    }

    /**
     * Is the stored hash one of a file of the item? True when no row is
     * stored: there is nothing to delete.
     *
     * An image file is below the node's ftppath and the image path, as the
     * replicator builds it. A snapin is one file, so the path ends in its
     * name. The base of a sync item is the real path on that node, which the
     * main server does not know, so its path may stand anywhere in the text.
     *
     * @param int    $node The storage node of the row.
     * @param string $hash The sha256 of the path text.
     * @param string $kind A key of ITEMS.
     * @param int    $item The item.
     *
     * @return bool
     */
    private static function _hashIsOfItem(int $node, string $hash, string $kind, int $item): bool
    {
        $st = self::$DB->link()->prepare(
            'SELECT `fhPath` FROM `fileHashes` WHERE `fhNodeID` = ? AND `fhPathHash` = ?'
        );
        $st->execute([$node, $hash]);
        $stored = $st->fetchColumn();
        $st->closeCursor();
        if (false === $stored) {
            return true;
        }
        $path = '';
        if ('image' === $kind) {
            $path = (new Image($item))->get('path');
        } elseif ('snapin' === $kind) {
            $path = (new Snapin($item))->get('file');
        } elseif ('syncpath' === $kind) {
            $path = (new SyncPath($item))->get('path');
        }
        $path = trim(FileHashCache::normalizePath((string)$path), '/');
        if ('' === $path) {
            return false;
        }
        if ('image' === $kind) {
            $base = (new StorageNode($node))->get('ftppath');
            return 0 === strpos($stored, FileHashCache::remoteKey($base, $path) . '/');
        }
        if ('snapin' === $kind) {
            return substr($stored, -strlen($path) - 1) === '/' . $path;
        }
        return false !== strpos($stored, '/' . $path . '/');
    }

    /**
     * Operation syncState.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _syncState(array $op, array $nodes): array
    {
        $kind = (string)($op['kind'] ?? '');
        $item = self::int($op['item'] ?? null, 1);
        $node = self::int($op['node'] ?? null, 1);
        $state = (string)($op['state'] ?? '');
        $message = $op['message'] ?? '';
        if (!self::_only($op, ['op', 'kind', 'item', 'node', 'state', 'message'])
            || !in_array($kind, SyncStateManager::KINDS, true)
            || !in_array($state, SyncStateManager::STATES, true)
            || null === $item || null === $node || !is_string($message) || strlen($message) > 4096
            || !self::_mayTarget($nodes, $node, $kind, $item)
        ) {
            return self::no();
        }
        return self::_wrote((new SyncStateManager())->record($kind, $item, $node, $state, $message));
    }

    /**
     * Operation cacheNode: a row of a node of N.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _cacheNode(array $op, array $nodes): array
    {
        $kind = (string)($op['kind'] ?? '');
        $id = self::int($op['id'] ?? null, 1);
        $node = self::int($op['node'] ?? null, 1);
        $sha = (string)($op['sha'] ?? '');
        if (null === $id || null === $node || !in_array($node, $nodes, true)
            || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
        ) {
            return self::no();
        }
        if ('restamp' === $kind && self::_only($op, ['op', 'kind', 'id', 'node', 'sha'])) {
            return SoftwareCache::restampNode($id, $node, $sha)
                ? self::yes(true)
                : self::no('the write failed');
        }
        $state = (string)($op['state'] ?? '');
        $message = $op['message'] ?? '';
        if ('record' !== $kind || !self::_only($op, ['op', 'kind', 'id', 'node', 'sha', 'state', 'message'])
            || 1 !== preg_match('/^[a-z]{1,16}$/', $state) || !is_string($message)
        ) {
            return self::no();
        }
        return SoftwareCache::recordNode($id, $node, $sha, $state, $message)
            ? self::yes(true)
            : self::no('the write failed');
    }

    /**
     * Operation syncCycle: the cycle stamps of nodes of N, on the clock of the
     * main server.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _syncCycle(array $op, array $nodes): array
    {
        $column = (string)($op['column'] ?? '');
        $ints = self::_nodeIDs($op['nodeIDs'] ?? null);
        if (!self::_only($op, ['op', 'column', 'nodeIDs'])
            || !in_array($column, ['ngmSyncCycleStart', 'ngmSyncCycleEnd'], true)
            || null === $ints || count(array_diff($ints, $nodes)) > 0
        ) {
            return self::no();
        }
        $st = self::$DB->link()->prepare(
            'UPDATE `nfsGroupMembers` SET `' . $column . '` = NOW() WHERE `ngmID` IN ('
            . implode(',', array_fill(0, count($ints), '?')) . ')'
        );
        return self::_wrote($st->execute($ints) ? $st->rowCount() : false);
    }

    /**
     * The sender node and the pinned node of a session.
     *
     * @param int $id The session.
     *
     * @return array|null
     */
    private static function _session($id): ?array
    {
        $st = self::$DB->link()->prepare(
            'SELECT `msSenderNode`, `msNodeID` FROM `multicastSessions` WHERE `msID` = ?'
        );
        $st->execute([(int)$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $row ? null : $row;
    }

    /**
     * Is a session the key's own to write: its sender node is in N, or it has
     * no sender and is pinned to a node of N? A session with no sender and no
     * pin is nobody's: only mcClaim takes it.
     *
     * @param array|null $row   The row of _session().
     * @param int[]      $nodes N.
     *
     * @return bool
     */
    private static function _mcOwn(?array $row, array $nodes): bool
    {
        if (null === $row) {
            return false;
        }
        $sender = (int)$row['msSenderNode'];
        if ($sender > 0) {
            return in_array($sender, $nodes, true);
        }
        return null !== $row['msNodeID'] && in_array((int)$row['msNodeID'], $nodes, true);
    }

    /**
     * Updates a session through its manager, and answers ok only when the
     * update succeeded.
     *
     * @param array $where The match.
     * @param array $set   friendly name => value
     *
     * @return array
     */
    private static function _updated(array $where, array $set): array
    {
        return (new MulticastSessionManager())->update($where, '', $set)
            ? self::yes(true)
            : self::no('the write failed');
    }

    /**
     * Operation mcClaim: the conditional UPDATE of claimSender(), for a node
     * of N. The session must not be held by another node.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array changed is true when the node holds the claim now
     */
    private static function _mcClaim(array $op, array $nodes): array
    {
        $id = self::int($op['session'] ?? null, 1);
        $node = self::int($op['node'] ?? null, 1);
        if (!self::_only($op, ['op', 'session', 'node']) || null === $id || null === $node
            || !in_array($node, $nodes, true) || null === self::_session($id)
        ) {
            return self::no();
        }
        return self::yes(MulticastSession::claimSender($id, $node));
    }

    /**
     * Operation mcRelease.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _mcRelease(array $op, array $nodes): array
    {
        $id = self::int($op['session'] ?? null, 1);
        if (!self::_only($op, ['op', 'session']) || null === $id || !self::_mcOwn(self::_session($id), $nodes)) {
            return self::no();
        }
        return self::_updated(['id' => $id], ['senderpid' => 0, 'sendernode' => null]);
    }

    /**
     * Operation mcState: the sender columns of a session, and the one write
     * that cancels a session with no task.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _mcState(array $op, array $nodes): array
    {
        $id = self::int($op['session'] ?? null, 1);
        $fields = $op['fields'] ?? null;
        if (!self::_only($op, ['op', 'session', 'fields']) || null === $id || !is_array($fields)
            || count($fields) < 1 || !self::_only($fields, MulticastSessionWrites::STATE_FIELDS)
            || !self::_mcOwn(self::_session($id), $nodes)
        ) {
            return self::no();
        }
        $states = [
            (int)self::getQueuedState(),
            (int)self::getProgressState(),
            (int)self::getCancelledState(),
            (int)self::getCompleteState(),
        ];
        $set = [];
        foreach ($fields as $name => $v) {
            switch ($name) {
                case 'stateID':
                    $v = self::int($v);
                    if (null === $v || !in_array($v, $states, true)) {
                        return self::no();
                    }
                    break;
                case 'senderpid':
                    $v = self::int($v);
                    if (null === $v) {
                        return self::no();
                    }
                    break;
                case 'sendernode':
                    // A reference: a node of N, or NULL, the release of a
                    // claim the key already holds (_mcOwn() passed above).
                    // Never a node the key does not hold.
                    if (null !== $v) {
                        $v = self::int($v, 1);
                        if (null === $v || !in_array($v, $nodes, true)) {
                            return self::no();
                        }
                    }
                    break;
                case 'senderstart':
                    $v = self::_time($v);
                    if (null === $v) {
                        return self::no();
                    }
                    break;
                case 'transferstart':
                    if (null !== $v) {
                        $v = self::_time($v);
                        if (null === $v) {
                            return self::no();
                        }
                    }
                    break;
                case 'name':
                    // Only the empty name of a session canceled with no task.
                    if ('' !== $v || (int)($fields['stateID'] ?? -1) !== (int)self::getCancelledState()) {
                        return self::no();
                    }
                    $st = self::$DB->link()->prepare(
                        'SELECT 1 FROM `multicastSessionsAssoc` WHERE `msID` = ? LIMIT 1'
                    );
                    $st->execute([$id]);
                    $has = $st->fetchColumn();
                    $st->closeCursor();
                    if (false !== $has) {
                        return self::no();
                    }
                    break;
            }
            $set[$name] = $v;
        }
        return self::_updated(['id' => $id], $set);
    }

    /**
     * Operation mcStats: the percent of a session.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _mcStats(array $op, array $nodes): array
    {
        $id = self::int($op['session'] ?? null, 1);
        $percent = self::int($op['percent'] ?? null);
        if (!self::_only($op, ['op', 'session', 'percent']) || null === $id || null === $percent
            || $percent > 100 || !self::_mcOwn(self::_session($id), $nodes)
        ) {
            return self::no();
        }
        return self::_updated(['id' => $id], ['percent' => $percent]);
    }

    /**
     * Operations mcCancel and mcComplete: the main server runs
     * MulticastSession::cancel() or complete() itself.
     *
     * @param array $op       The operation.
     * @param int[] $nodes    N.
     * @param bool  $complete true for complete(), false for cancel()
     *
     * @return array
     */
    private static function _mcEnd(array $op, array $nodes, bool $complete): array
    {
        $id = self::int($op['session'] ?? null, 1);
        $await = $op['await'] ?? false;
        if (!self::_only($op, $complete ? ['op', 'session', 'await'] : ['op', 'session'])
            || null === $id || !is_bool($await) || !self::_mcOwn(self::_session($id), $nodes)
        ) {
            return self::no();
        }
        $session = new MulticastSession($id);
        return self::yes($complete ? $session->complete($await) : $session->cancel());
    }
}
