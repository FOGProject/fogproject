<?php
/**
 * Persistent moves of Current between pools on one native storage node
 * (#3128, ADR 0072).
 *
 * One rule stands above all others: FOG renames or deletes an old folder only
 * when the new folder was checked in that same step and is right. In doubt the
 * old files stay.
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\FOGSSH;
use FOG\Net\NetworkScopes;
use FOG\Net\PoolReader;
use FOG\Router\HTTPResponseCodes;
use FOG\Service\FileDeleter;
use FOG\Service\NodeWrites;

/**
 * The main server owns the job, the switch and the delete. The node copies.
 *
 * An exception in a step means "wait": the job keeps its state, shows the text
 * and looks again a minute later. So a node that does not answer never ends a
 * job. Only _fail(), _keep() and _done() end one.
 */
final class ImageMoveJob extends FOGBase
{
    const QUEUED = 'queued';
    const COPYING = 'copying';
    const STAGED = 'staged';
    const SWITCHED = 'switched';
    const RETIRING = 'retiring';
    const FAILED = 'failed';
    const ARCHIVES = 'archives';
    const CANCELED = 'canceled';
    /** The starts of a copy before the job fails. */
    const STARTS = 3;
    /** The refused renames of the old folder before FOG keeps it. */
    const REFUSALS = 5;
    /** Seconds that a cancel waits for the node. */
    const STOP_LIMIT = 5;
    const LABEL = 'Current image move';
    /** The code of a wait because the new files are missing. A person must look. */
    const NEW_MISSING = HTTPResponseCodes::HTTP_GONE;
    /** `snapins` of the plan: what the last look said about snapins in the old folder. */
    const SNAPINS_NONE = 'none';
    const SNAPINS_HAS = 'has';
    /** That look failed. */
    const SNAPINS_UNKNOWN = 'unknown';

    /** Start a move through the same scopes as choosing a pool for an image. */
    public static function request(int $imageID, int $nodeID, int $poolID, string $kind = 'current', ?int $source = null): void
    {
        if (self::ARCHIVES === $kind && null !== $source) {
            self::_requestArchives($imageID, $nodeID, $source, $poolID);
            return;
        }
        if ('current' !== $kind || null !== $source) {
            throw self::_refusal(_('Choose a move kind and its source pool.'));
        }
        WimImport::guard(static function () use ($imageID, $nodeID, $poolID): void {
            [$image, $node] = self::_seen($imageID, $nodeID);
            $pools = self::_refusing(static function () use ($image, $node, $imageID, $nodeID, $poolID): array {
                self::_assertUsesNode($image, $node);
                self::_assertNotRefused($image);
                return StoragePaths::movePools($imageID, $nodeID, $poolID);
            }, $node);
            $release = self::_lock($imageID, $node, $pools['from']['ftppath'], (string)$image->get('path'));
            try {
                self::_start($image, $node, $poolID, 0);
            } finally {
                $release();
            }
        }, self::LABEL);
    }

    /** Start a failed move again, with a new token and all checks of a request. */
    public static function retry(int $imageID, ?string $shown = null): void
    {
        WimImport::guard(static function () use ($imageID, $shown): void {
            [$job, $plan, $image, $node] = self::_held($imageID);
            if (self::ARCHIVES === ($plan['kind'] ?? null)) {
                self::_changeArchiveJob($job, $shown, false);
                return;
            }
            $release = self::_lock($imageID, $node, $plan['from']['ftppath'], $plan['path']);
            try {
                [$job, $plan] = self::_read($imageID);
                self::_assertShown($job, $plan, $shown);
                if (self::FAILED !== $job['imjState']) {
                    throw self::_refusal(_('Only a move that failed can start again.'));
                }
                if (!(int)$job['imjNewGone']) {
                    try {
                        self::_removeCopy($job, $plan, $node, static function (): void {
                        });
                    } catch (\PDOException $error) {
                        throw $error;
                    } catch (\RuntimeException $error) {
                        throw self::_refusal(sprintf(
                            _('FOG cannot delete the folder %1$s now, so the move cannot start again. Try again later. The reason: %2$s'),
                            self::_paths($plan)['new'],
                            StoragePaths::screenText(self::_poolProblem($error->getMessage(), self::_shortText($error)), $node)
                        ));
                    }
                }
                self::_start($image, $node, (int)$plan['target'], (int)$job['imjID']);
            } finally {
                $release();
            }
        }, self::LABEL);
    }

    /**
     * End a move. It changes no file: FOG keeps the pool that is recorded now.
     *
     * @param string|null $shown `shown` of the status() that the user read, null
     *                           for a client that has no text for the user
     *
     * @return array{text: string, folders: list<array{path: string, incomplete: bool}>}
     *         the folders that can stay on the node, and a text about them, ''
     *         for none
     */
    public static function cancel(int $imageID, ?string $shown = null): array
    {
        return WimImport::guard(static function () use ($imageID, $shown): array {
            [$job, $plan, , $node] = self::_held($imageID);
            if (self::ARCHIVES === ($plan['kind'] ?? null)) {
                self::_changeArchiveJob($job, $shown, true);
                return ['text' => '', 'folders' => []];
            }
            $locked = self::_lockRoot($job, $plan);
            // Before the lock: the node, or a name server, can answer late. Every
            // other page of this user waits for a session that is open.
            $looks = [];
            if (self::_isAfterSwitch($job)) {
                if (PHP_SESSION_ACTIVE === session_status()) {
                    session_write_close();
                }
                $looks[$job['imjID']] = self::_snapinsForCancel($plan, $node);
            }
            $release = self::_lock($imageID, $node, $locked, $plan['path']);
            try {
                [$job, $plan] = self::_read($imageID);
                self::_assertShown($job, $plan, $shown);
                if (self::_lockRoot($job, $plan) !== $locked) {
                    throw self::_refusal(_('Another operation is using the image files. Try again.'));
                }
                if (self::_isAfterSwitch($job)) {
                    // No look is there when the move switched since the first read.
                    $plan['snapins'] = $looks[$job['imjID']] ?? self::_snapinsForCancel($plan, $node);
                }
                $text = self::_leftText($job, $plan);
                $said = StoragePaths::canReadPath((int)$job['imjNodeID']) ? $text : self::_leftText($job, $plan, true);
                self::$DB->retryTransaction(static function () use ($job, $plan, $text): void {
                    StoragePaths::releaseCurrentMove((int)$job['imjImageID'], (int)$job['imjNodeID']);
                    self::_end($job, $plan, Audit::IMAGE_MOVE_CANCELED, $text);
                });
            } finally {
                $release();
            }
            if (self::COPYING === $job['imjState']) {
                self::_stop($node, $plan['token']);
            }
            return ['text' => $said, 'folders' => self::_left($job, $plan)];
        }, self::LABEL);
    }

    /**
     * Does FOG move one of these images now? The fence goes down with the
     * switch, and the old files are still there then. So the fence alone does
     * not answer this.
     */
    public static function isMoving(array $imageIDs): bool
    {
        $imageIDs = self::positiveIntIds($imageIDs);
        return [] !== $imageIDs && false !== self::_query(
            'SELECT 1 FROM imageMoveJobs WHERE imjState <> ? AND imjImageID IN ('
            . implode(',', array_fill(0, count($imageIDs), '?')) . ') LIMIT 1',
            array_merge([self::FAILED], array_values($imageIDs))
        )->fetchColumn();
    }

    /**
     * The one rule for the offer, the start and the view of a move: can the user
     * see the storage node, and every storage group of the image? The caller
     * checks the image and the permission. It needs no `storagenode.view`: the
     * list of the pools names the node to this user already.
     */
    public static function isPlaceSeen(int $imageID, int $nodeID): bool
    {
        [$groups] = StoragePools::groupsAndMaster($imageID);
        return Authorization::objectInScope('storagenode', $nodeID) && null === StoragePools::hiddenGroup($groups);
    }

    /**
     * Where the image is, and where a move can take it. It has each native node
     * of the storage groups of the image that isPlaceSeen() allows. A node that
     * is turned off, and one whose own folder has no record, has no targets.
     *
     * @return list<array{id: int, name: string, pool: array{id: ?int, path: string}, targets: list<array{id: int, path: string}>}>
     */
    public static function places(int $imageID): array
    {
        return array_map(static function (array $place): array {
            return [
                'id' => $place['id'], 'name' => $place['name'], 'pool' => $place['pool'],
                'targets' => $place['enabled'] && null !== $place['pool']['id'] ? $place['others'] : []
            ];
        }, self::_places($imageID));
    }

    /** Does the image page have the tab: is there a job, or a node with two or more pools? */
    public static function hasPlaces(int $imageID): bool
    {
        return [] !== array_filter(array_column(self::_places($imageID), 'others')) || null !== self::status($imageID)
            || [] !== self::archiveChoices($imageID);
    }

    /** The places of the image that the user can see, as StoragePaths::currentPlaces(). */
    private static function _places(int $imageID): array
    {
        return WimImport::guard(static function () use ($imageID): array {
            self::_assertMain();
            // An edition has no files of its own.
            if (WimEdition::isEdition(new Image($imageID))) {
                return [];
            }
            [$groups] = StoragePools::groupsAndMaster($imageID);
            return array_values(array_filter(
                StoragePaths::currentPlaces($imageID, $groups),
                static function (array $place) use ($imageID): bool {
                    return self::isPlaceSeen($imageID, $place['id']);
                }
            ));
        }, self::LABEL);
    }

    /**
     * What the job of an image does now, for the page and the API.
     *
     * The caller checks image.view and the object scope of the image. A job that
     * the user must not see looks like no job.
     *
     * @return array{kind?: 'archives', nodeID: int, from: array{id: int, path: string}, to: array{id: int, path: string}, state: string, message: string, needsHelp: bool, folders: list<array{path: string, incomplete: bool}>, snapins: string, shown: string, createdBy: string, created: string, updated: string, canRetry: bool, canCancel: bool}|null
     *         null for no job. folders: what a cancel can leave. snapins: what
     *         to do about snapins in them, '' for none. shown: for a
     *         cancel or a retry of what the user reads here. created and
     *         updated: as stored
     */
    public static function status(int $imageID): ?array
    {
        return WimImport::guard(static function () use ($imageID): ?array {
            self::_assertMain();
            $job = self::_query('SELECT *, TIMESTAMPDIFF(SECOND, imjUpdated, NOW()) AS idle'
                . ' FROM imageMoveJobs WHERE imjImageID = ?', [$imageID])->fetch(\PDO::FETCH_ASSOC);
            return $job && self::isPlaceSeen($imageID, (int)$job['imjNodeID']) ? self::_view($job) : null;
        }, self::LABEL);
    }

    /**
     * What FOG said when it ended the last move of an image and kept the old
     * files. The job is gone then, so this is its audit row. The next move, or
     * the end of the audit row, ends it.
     *
     * The caller checks image.view and the object scope of the image.
     *
     * @return array{text: string, time: string, node: string}|null time: as
     *         stored. node: its name. Null when the last move had another end,
     *         when there is a move now, and when the storage node is not there
     *         any more or the user must not see it
     */
    public static function lastKept(int $imageID): ?array
    {
        return WimImport::guard(static function () use ($imageID): ?array {
            self::_assertMain();
            if (false !== self::_query('SELECT 1 FROM imageMoveJobs WHERE imjImageID = ?', [$imageID])->fetchColumn()) {
                return null;
            }
            // The index alSubject finds the rows of the image.
            $row = self::_query(
                "SELECT alType, alText, alCreatedTime FROM auditLog WHERE alSubjectType = 'image' AND alSubjectID = ?"
                . ' AND alType IN (?, ?, ?, ?) ORDER BY alID DESC LIMIT 1',
                [$imageID, Audit::IMAGE_MOVE_REQUESTED, Audit::IMAGE_MOVE_COMPLETED, Audit::IMAGE_MOVE_KEPT, Audit::IMAGE_MOVE_CANCELED]
            )->fetch(\PDO::FETCH_ASSOC);
            // The start of the text is the one of _audit().
            if (!$row || Audit::IMAGE_MOVE_KEPT !== $row['alType']
                || 1 !== preg_match('/\ANode ([1-9]\d{0,9}), pool \d+ to \d+\. (.+)\z/s', $row['alText'], $part)
                || !self::isPlaceSeen($imageID, (int)$part[1])
            ) {
                return null;
            }
            $node = new StorageNode((int)$part[1]);
            return $node->isValid() ? ['text' => $part[2], 'time' => $row['alCreatedTime'], 'node' => (string)$node->get('name')] : null;
        }, self::LABEL);
    }

    /** The answer of status() for a row. */
    private static function _view(array $job): array
    {
        $plan = self::_plan($job);
        if (self::ARCHIVES === ($plan['kind'] ?? null)) {
            return self::_archiveView($job, $plan);
        }
        $state = $job['imjState'];
        $texts = [
            self::QUEUED => _('The move waits for earlier writes to end. It starts in a few minutes.'),
            self::COPYING => _('The storage node copies the files. The image is still in its old pool.'),
            self::STAGED => _('The copy is complete. FOG checks it before it uses the new pool.'),
            self::SWITCHED => _('The image is in its new pool. FOG checks the new files before it removes the old ones.'),
            self::RETIRING => _('The image is in its new pool. FOG removes the old files.'),
            self::FAILED => _('The move failed. The image is still in its old pool.'),
        ];
        // Without a reason the texts above are for all.
        $reason = (string)$job['imjReason'];
        if ('' !== $reason && !StoragePaths::canReadPath((int)$job['imjNodeID'])) {
            $reason = $plan['short'] ?? self::_noPoolText();
        }
        $isFailed = self::FAILED === $state;
        $pool = static function (string $side) use ($plan): array {
            return ['id' => (int)$plan[$side]['id'], 'path' => $plan[$side]['path']];
        };
        $message = '' === $reason ? ($texts[$state] ?? _('Unknown move state.'))
            : ($isFailed ? $reason : sprintf(_('FOG tries again in a minute. %s'), $reason));
        // The locks of a cancel. While one is busy, the cancel is a 409.
        $isBusy = StorageNode::isImageFilesLocked(
            (int)$job['imjImageID'],
            (string)(new StorageNode((int)$job['imjNodeID']))->get('ip'),
            self::_lockRoot($job, $plan) . '/' . trim($plan['path'], '/')
        );
        return [
            'nodeID' => (int)$job['imjNodeID'],
            'from' => $pool('from'),
            'to' => $pool('to'),
            'state' => $state,
            // Why the user cannot cancel now.
            'message' => $isBusy ? $message . ' ' . _('FOG works on the image files now, so you cannot cancel the move. Try again in a minute.') : $message,
            // The mark stays in the plan when the next look has no reason.
            'needsHelp' => $isFailed || ('' !== $reason && ($plan['isNewMissing'] ?? false)),
            'folders' => self::_left($job, $plan),
            // For the dialog of a cancel. It can be one look old.
            'snapins' => self::_snapinsLeft($job, $plan, !StoragePaths::canReadPath((int)$job['imjNodeID'])),
            'shown' => self::_shown($job, $plan),
            'createdBy' => $job['imjUser'],
            'created' => $job['imjCreated'],
            'updated' => $job['imjUpdated'],
            'canRetry' => $isFailed,
            'canCancel' => !$isBusy,
        ];
    }

    /**
     * A pool must remain available until the move ends. A failed move still has
     * files to remove there, so only the removal of the pool is refused then.
     */
    public static function assertPoolNotMoving(int $nodeID, int $poolID, bool $isRemoval = false): void
    {
        $rows = self::_query(
            'SELECT imjPlan FROM imageMoveJobs WHERE imjNodeID = ? AND imjState <> ?',
            [$nodeID, $isRemoval ? '' : self::FAILED]
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($rows as $stored) {
            $plan = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
            $uses = in_array($poolID, [$plan['source'], $plan['target']], true);
            if (!$uses && self::ARCHIVES === ($plan['kind'] ?? null)) {
                $resolved = StoragePaths::archiveStore($nodeID, $poolID, false, false, true);
                $uses = in_array($resolved['poolID'], [$plan['from']['poolID'], $plan['to']['poolID']], true);
            }
            if ($uses) {
                throw self::_refusal(_('An image move uses this storage pool. Wait until the move ends, or cancel it on the page of the image.'));
            }
        }
    }

    /** One step per job, from the existing FileDeleter service on the main server. */
    public static function runAll(): void
    {
        if (NodeWrites::active()) {
            return;
        }
        WimImport::guard(static function (): void {
            $ids = self::_query('SELECT imjID FROM imageMoveJobs WHERE imjState <> ? OR imjNewGone = 0 ORDER BY imjID', [self::FAILED])
                ->fetchAll(\PDO::FETCH_COLUMN);
            if ([] === $ids) {
                return;
            }
            // What the last look read about the image stores can be old. This
            // look is each minute, so between two passes of the service.
            StoreUser::clear();
            NetworkScopes::forgetAddresses();
            // Now, because each step holds the lock of its image files.
            StoragePaths::lookUpNames();
            foreach ($ids as $id) {
                try {
                    self::_pass((int)$id);
                } catch (\Throwable $error) {
                    self::logFault(self::LABEL . ': ' . $error->getMessage());
                }
            }
            StoreUser::clear();
        }, self::LABEL);
    }

    private static function _pass(int $id): void
    {
        $job = self::_job($id);
        if (!$job) {
            return;
        }
        $state = $job['imjState'];
        $plan = self::_plan($job);
        if (self::ARCHIVES === ($plan['kind'] ?? null)) {
            return;
        }
        $release = StorageNode::lockImageFiles(
            (int)$job['imjImageID'],
            $plan['address'],
            self::_lockRoot($job, $plan) . '/' . trim($plan['path'], '/'),
            0
        );
        if ($release === null) {
            return;
        }
        $connection = self::$DB->link();
        $connectionID = self::_connectionID($connection);
        // The lock ends with the connection, and a delete of the storage node
        // takes the row away without the lock.
        $alive = static function () use ($connection, $connectionID, $id): void {
            if (self::$DB->link() !== $connection || self::_connectionID($connection) !== $connectionID) {
                throw new \RuntimeException(_('The move lost its database connection.'));
            }
            if (false === self::_query('SELECT 1 FROM imageMoveJobs WHERE imjID = ?', [$id])->fetchColumn()) {
                throw self::_openProblem(_('The move was removed.'));
            }
        };
        try {
            $job = self::_job($id);
            if (!$job || $job['imjState'] !== $state) {
                return;
            }
            self::_step($job, self::_plan($job), $alive);
        } catch (\Throwable $error) {
            $alive();
            // The page shows it. The texts of a move are RuntimeExceptions. Any
            // other text is for the log: it can name what the user cannot see.
            // $short is for a reader who may not see the storage node.
            if ($error instanceof \PDOException) {
                $reason = $short = _('The database could not record the move.');
            } elseif ($error instanceof \RuntimeException) {
                $reason = mb_substr($error->getMessage(), 0, 1000);
                $short = mb_substr(self::_shortText($error), 0, 1000);
            } else {
                $reason = $short = _('FOG could not do this step. The log of the FOGFileDeleter service says why.');
            }
            if (self::FAILED === $state) {
                // The page of a failed move still shows why it failed.
                $more = _('FOG cannot delete the copy yet: %s');
                $reason = $plan['why'] . ' ' . sprintf($more, $reason);
                $short = ($plan['whyShort'] ?? self::_noPoolText()) . ' ' . sprintf($more, $short);
            }
            // The step can have changed the plan, so this reads it again.
            $stored = self::_job($id);
            if ($stored) {
                // isNewMissing is for needsHelp of status().
                $now = ['short' => $short, 'isNewMissing' => self::NEW_MISSING === $error->getCode()] + self::_plan($stored);
                self::_query('UPDATE imageMoveJobs SET imjReason = ?, imjPlan = ?, imjUpdated = NOW() WHERE imjID = ?', [$reason, self::_encode($now), $id]);
            }
            if ($error instanceof \PDOException || $reason !== $job['imjReason']) {
                self::_log($job, sprintf(_('The move waits: %s'), $error->getMessage()));
            }
        } finally {
            $release();
        }
    }

    private static function _step(array $job, array $plan, callable $alive): void
    {
        $node = new StorageNode((int)$job['imjNodeID']);
        $isAfterSwitch = self::_isAfterSwitch($job);
        try {
            self::_assertAddress($node, $plan);
        } catch (\RuntimeException $error) {
            $isAfterSwitch && self::_recordSnapins($job, $plan, self::SNAPINS_UNKNOWN);
            throw $error;
        }
        $isEarly = in_array($job['imjState'], [self::QUEUED, self::SWITCHED], true) && (int)$job['age'] < ImageEngineJob::SETTLE_SECONDS;
        $roots = [];
        try {
            // Also in the wait: the page shows what this look says.
            $roots = $isAfterSwitch ? self::_rootsAfterSwitch($job, $plan, $node) : [];
        } catch (\RuntimeException $error) {
            if (!$isEarly || $error instanceof \PDOException) {
                throw $error;
            }
        }
        if ($isEarly) {
            return;
        }
        switch ($job['imjState']) {
            case self::QUEUED:
                self::_queued($job, $plan, $node, $alive);
                break;
            case self::COPYING:
                self::_copying($job, $plan, $node, $alive);
                break;
            case self::STAGED:
                self::_staged($job, $plan, $node, $alive);
                break;
            case self::SWITCHED:
                self::_switched($job, $plan, $node, $alive, $roots);
                break;
            case self::RETIRING:
                self::_retiring($job, $plan, $node, $alive, $roots);
                break;
            case self::FAILED:
                self::_removeCopy($job, $plan, $node, $alive);
                break;
            default:
                throw self::_openProblem(_('The move has an unknown state.'));
        }
    }

    private static function _assertAddress(StorageNode $node, array $plan): void
    {
        if (!$node->isValid() || $node->get('ip') !== $plan['address'] || (int)$node->sshPort() !== $plan['port']) {
            throw self::_openProblem(_('The address of the storage node changed during the move. Cancel the move, then start it again.'));
        }
    }

    /** Reads the files of the image again, after the earlier writes ended. */
    private static function _queued(array $job, array $plan, StorageNode $node, callable $alive): void
    {
        $why = self::_changed($job, $plan);
        if ('' !== $why) {
            self::_fail($job, $plan, $why);
            return;
        }
        if (self::_hasSnapins($plan, self::_assertPoolsRight($node, $plan))) {
            self::_fail($job, $plan, ...self::_snapinTexts());
            return;
        }
        self::_session($node, static function (FOGSSH $ssh) use ($job, $plan, $alive): void {
            $files = new ImageMoveFiles($ssh, $alive);
            $path = self::_paths($plan, 'ftppath')['old'];
            $list = $files->exists($path) ? $files->listing($path) : null;
            if (null === $list || !array_filter($list)) {
                self::_fail($job, $plan, _('The folder of the image has no files, or it has a link, a special file or a name that FOG cannot move.'));
                return;
            }
            $alive();
            self::_store($job, self::COPYING, ['imjPlan' => self::_encode(['files' => $list] + $plan)]);
        });
    }

    /** Looks at the copy, and starts it when it does not run. */
    private static function _copying(array $job, array $plan, StorageNode $node, callable $alive): void
    {
        self::_session($node, static function (FOGSSH $ssh) use ($job, $plan, $node, $alive): void {
            $files = new ImageMoveFiles($ssh, $alive);
            $status = $ssh->moveStatus($plan['token']);
            if (null === $status) {
                throw self::_openProblem(_('The storage node does not say whether the copy runs.'));
            }
            if ('running' === $status) {
                self::_store($job, self::COPYING);
                return;
            }
            $result = $files->result($plan['token']);
            if (null !== $result) {
                if ('copied' !== $result['state'] || 'mismatch' === $result['manifest'] || '' !== $result['reason']) {
                    self::_fail($job, $plan, ...self::_resultTexts($result));
                    return;
                }
                self::_store($job, self::STAGED, ['imjPlan' => self::_encode(['manifest' => $result['manifest']] + $plan)]);
                return;
            }
            if ((int)$job['imjStarts'] >= self::STARTS) {
                self::_fail($job, $plan, _('The copy was stopped three times before it ended.'));
                return;
            }
            // The end of another move on this node removes this folder when it
            // is empty. Without the check of the pools, it would be made on
            // the system disk when the disk of the pool is not mounted.
            self::_assertPoolsRight($node, $plan);
            $files->moveFolder($plan['to']['ftppath'], $plan['server']);
            // Before the start: a kill here costs one start and nothing else.
            self::_store($job, self::COPYING, ['imjStarts' => (int)$job['imjStarts'] + 1]);
            $paths = self::_paths($plan);
            $rows = [];
            foreach ((new ImageManifestFileManager())->forGeneration((int)$job['imjImageID'], $plan['generation']) as $name => $row) {
                $rows[] = [base64_encode((string)$name), (int)$row['size'], (string)$row['sha256']];
            }
            $files->putJob($plan['token'], [
                'token' => $plan['token'], 'from' => base64_encode($paths['old']), 'to' => base64_encode($paths['new']), 'manifest' => $rows
            ]);
            $alive();
            $ssh->startMove($plan['token']);
        });
    }

    /** Puts the copy at the image path of the new pool, and records the new pool. */
    private static function _staged(array $job, array $plan, StorageNode $node, callable $alive): void
    {
        $more = ' ' . sprintf(
            _('If the folder %s is there, FOG does not use it. Delete it by hand before you retry the move.'),
            self::_paths($plan)['target']
        );
        $why = self::_changed($job, $plan);
        if ('' !== $why) {
            self::_fail($job, $plan, $why . $more);
            return;
        }
        $roots = self::_assertPoolsRight($node, $plan);
        if (self::_hasSnapins($plan, $roots)) {
            [$why, $short] = self::_snapinTexts();
            self::_fail($job, $plan, $why . $more, $short . $more);
            return;
        }
        if (self::_isInUse((int)$job['imjImageID'], (int)$job['imjNodeID'])) {
            throw self::_openProblem(_('A task, a multicast or a capture uses the image on this storage node. FOG waits until it ends.'));
        }
        self::_session($node, static function (FOGSSH $ssh) use ($job, $plan, $alive, $roots): void {
            $files = new ImageMoveFiles($ssh, $alive);
            $paths = self::_paths($plan, 'ftppath');
            $root = $plan['to']['ftppath'];
            self::_assertCopyEnded($ssh, $plan);
            // The target can be there from a rename that was done.
            $fail = static function (string $why, ?string $short = null) use ($job, $plan, $files, $paths): void {
                $more = !$files->exists($paths['target']) ? '' : ' ' . sprintf(
                    _('Something is at %s. FOG does not use this folder. Delete it by hand before you retry the move.'),
                    self::_paths($plan)['target']
                );
                self::_fail($job, $plan, $why . $more, ($short ?? $why) . $more);
            };
            if (ImageMoveFiles::RIGHT !== $files->look($plan['from']['ftppath'], $plan['path'], $plan['files'])) {
                $fail(_('The files of the image changed during the copy.'));
                return;
            }
            $isStaged = $files->exists($paths['new']);
            if ($isStaged) {
                if ($files->exists($paths['target'])) {
                    $fail(_('The place of the image in the new storage pool is not free.'));
                    return;
                }
                if (ImageMoveFiles::RIGHT !== $files->look($root, substr($paths['new'], strlen($root) + 1), $plan['files'])) {
                    $fail(_('The copy does not have the same files as the image.'));
                    return;
                }
                $files->folder($root, $plan['path'], true);
                self::_assertNoMounts($ssh, $plan, $roots);
                $alive();
                if (!$ssh->publishCurrentMove($paths['new'], $paths['target'])) {
                    $fail(_('The storage node refused to put the copy in its place.'));
                    return;
                }
            }
            if (!$isStaged && ImageMoveFiles::RIGHT !== $files->look($root, $plan['path'], $plan['files'])) {
                $fail(_('The copy is not there, or its files changed.'));
                return;
            }
            // The end of another move can have removed it since the rename.
            $files->moveFolder($root, $plan['server']);
            // Each folder that has a new name in it, up to the pool.
            $folders = [dirname(self::_paths($plan)['new'])];
            for ($folder = dirname(self::_paths($plan)['target']); strlen($folder) >= strlen($plan['to']['path']); $folder = dirname($folder)) {
                $folders[] = $folder;
            }
            $ssh->syncCurrentMove(...$folders);
            if (ImageMoveFiles::RIGHT !== $files->look($root, $plan['path'], $plan['files'])) {
                $fail(_('The files in the new storage pool changed after the copy.'));
                return;
            }
            $alive();
            try {
                self::$DB->retryTransaction(static function () use ($job, $plan): void {
                    self::_assertPools((int)$job['imjNodeID'], $plan);
                    StoragePaths::switchCurrentMove((int)$job['imjImageID'], (int)$job['imjNodeID'], $plan);
                    self::_markCheck((int)$job['imjImageID'], (int)$job['imjNodeID'], $plan);
                    self::_store($job, self::SWITCHED);
                    // Without its row nothing looks after the old files.
                    if (self::SWITCHED !== (self::_job((int)$job['imjID'])['imjState'] ?? '')) {
                        throw self::_openProblem(_('The move was removed.'));
                    }
                });
            } catch (\RuntimeException $error) {
                if (HTTPResponseCodes::HTTP_CONFLICT !== $error->getCode()) {
                    throw $error;
                }
                $fail($error->getMessage(), self::_shortText($error));
            }
        });
    }

    /**
     * Puts the old folder aside, when the new one is right and nobody uses the old one.
     *
     * @param array $roots of _rootsAfterSwitch()
     */
    private static function _switched(array $job, array $plan, StorageNode $node, callable $alive, array $roots): void
    {
        self::_session($node, static function (FOGSSH $ssh) use ($job, $plan, $node, $alive, $roots): void {
            $files = new ImageMoveFiles($ssh, $alive);
            $paths = self::_paths($plan, 'ftppath');
            $shown = self::_paths($plan);
            if (!self::_isNewRight($files, $plan, $shown['old'])) {
                self::_keep($job, $plan, $shown['old'], _('The files in the new storage pool changed, so FOG did not compare them.'));
                return;
            }
            if (!$files->exists($paths['old'])) {
                if ($files->exists($paths['aside'])) {
                    // A rename with no answer that was done later.
                    self::_store($job, self::RETIRING);
                } else {
                    self::_done($job, $plan, $ssh, $files);
                }
                return;
            }
            // Before the look at the old files: a snapin there is a change too,
            // and the reason must name it.
            self::_assertNoSnapins($plan, $roots);
            if (ImageMoveFiles::RIGHT !== $files->look($plan['from']['ftppath'], $plan['path'], $plan['files'])) {
                self::_keep($job, $plan, $shown['old'], _('The old files changed after the copy.'));
                return;
            }
            if (self::_isPoolShared($ssh, $files, $plan)) {
                self::_keep($job, $plan, $shown['old'], _('Another FOG server can use the old storage pool.'));
                return;
            }
            try {
                $user = self::_userOfOld($job, $plan, $node);
                $who = null === $user ? null
                    : sprintf(_('The image %1$s (ID %2$d) can still need the old folder %3$s.'), $user['name'] ?? '', $user['id'] ?? 0, $shown['old']);
            } catch (\Exception $error) {
                // A conflict is about this move alone, so the page can show it.
                if ($error instanceof \PDOException
                    || ($error instanceof \RuntimeException && HTTPResponseCodes::HTTP_CONFLICT === $error->getCode())
                ) {
                    throw $error;
                }
                $who = $error->getMessage();
            }
            if (null !== $who) {
                $why = sprintf(_('Another image uses the folder %s, or FOG cannot tell whether it does.'), $shown['old']);
                // The page shows the reason also to a user who cannot see the
                // other image or its node, so only the log of the service names
                // them.
                if ($why !== $job['imjReason']) {
                    self::_log($job, $who);
                }
                throw self::_openProblem($why);
            }
            if ($files->exists($paths['aside'])) {
                throw self::_openProblem(sprintf(_('Something is at %s. Look at it, then move it away by hand.'), $shown['aside']));
            }
            self::_assertNoMounts($ssh, $plan, $roots, $shown['old']);
            self::_assertNewWrites($ssh, $files, $plan, $shown['old']);
            $files->moveFolder($plan['from']['ftppath'], $plan['server']);
            // The look for a user can take minutes. The last checks before the
            // old folder gets another name are these.
            $roots = self::_rootsAfterSwitch($job, $plan, $node);
            self::_assertNoSnapins($plan, $roots);
            if (ImageMoveFiles::RIGHT !== $files->look($plan['to']['ftppath'], $plan['path'], $plan['files'])
                || ImageMoveFiles::RIGHT !== $files->look($plan['from']['ftppath'], $plan['path'], $plan['files'])
            ) {
                throw self::_openProblem(_('The files changed during the check.'));
            }
            self::_store($job, self::RETIRING);
            $alive();
            if (!$ssh->publishCurrentMove($paths['old'], $paths['aside'])) {
                // The cause can be over at the next look: the end or the retry
                // of another move takes the folder of the moves away for a
                // moment. The count is in the row, so a restart keeps it.
                $why = _('The storage node refused to put the old folder aside.');
                $refusals = ($plan['refusals'] ?? 0) + 1;
                if ($refusals >= self::REFUSALS) {
                    self::_keep($job, $plan, $shown['old'], $why);
                    return;
                }
                self::_store($job, self::RETIRING, ['imjPlan' => self::_encode(['refusals' => $refusals] + $plan)]);
                throw self::_openProblem($why);
            }
            $ssh->syncCurrentMove(dirname($shown['old']), dirname($shown['aside']));
        });
    }

    /**
     * Deletes the old folder. No other method deletes one.
     *
     * @param array $roots of _rootsAfterSwitch()
     */
    private static function _retiring(array $job, array $plan, StorageNode $node, callable $alive, array $roots): void
    {
        self::_session($node, static function (FOGSSH $ssh) use ($job, $plan, $alive, $roots): void {
            $files = new ImageMoveFiles($ssh, $alive);
            $paths = self::_paths($plan, 'ftppath');
            $shown = self::_paths($plan);
            $isOldThere = $files->exists($paths['old']);
            $isStarted = 1 === (int)$job['imjDeleting'];
            if (!$files->exists($paths['aside'])) {
                if ($isStarted) {
                    self::_done($job, $plan, $ssh, $files, $isOldThere);
                } elseif ($isOldThere) {
                    // A stop came before the rename.
                    self::_store($job, self::SWITCHED);
                } elseif (ImageMoveFiles::MISSING === $files->look($plan['to']['ftppath'], $plan['path'], $plan['files'])) {
                    throw self::_openProblem(
                        sprintf(_('The new files and the old files are missing. Look for them in %1$s and %2$s.'), $shown['target'], $shown['old']),
                        self::NEW_MISSING
                    );
                } else {
                    self::_done($job, $plan, $ssh, $files);
                }
                return;
            }
            self::_assertNewWrites($ssh, $files, $plan, $shown['aside']);
            if (!$isStarted) {
                self::_assertNoSnapins($plan, $roots);
            }
            // The last checks before the delete. Nothing comes between them and
            // the delete but the mark.
            if (!self::_isNewRight($files, $plan, $shown['aside'], $isStarted)) {
                self::_keep($job, $plan, $shown['aside'], _('The files in the new storage pool changed, so FOG did not compare them.'));
                return;
            }
            // A delete that was cut off left a part of them.
            if (!$isStarted && ImageMoveFiles::RIGHT !== $files->look($plan['from']['ftppath'], substr($paths['aside'], strlen($plan['from']['ftppath']) + 1), $plan['files'])) {
                self::_keep($job, $plan, $shown['aside'], _('The old files changed after the copy.'));
                return;
            }
            // A mount can show the old folder at the image path of the new
            // pool. Then each look is right, and the delete takes both.
            self::_assertNoMounts($ssh, $plan, $roots, $shown['aside']);
            self::_orOnlyCopy($shown['aside'], static function () use ($ssh, $shown): void {
                if ($ssh->isSameFolder($shown['target'], $shown['aside'])) {
                    throw self::_openProblem(sprintf(_('The folders %1$s and %2$s are one and the same.'), $shown['target'], $shown['aside']));
                }
            });
            self::_store($job, self::RETIRING, ['imjDeleting' => 1]);
            $alive();
            if (!$ssh->delete($paths['aside'])) {
                throw self::_openProblem(sprintf(_('FOG could not delete all of %s. This folder can be incomplete.'), $shown['aside']));
            }
            self::_done($job, $plan, $ssh, $files, $isOldThere);
        });
    }

    /** Deletes the copy of a failed move. It never touches the image path. */
    private static function _removeCopy(array $job, array $plan, StorageNode $node, callable $alive): void
    {
        // Without this, a disk that is not mounted looks like a deleted folder.
        self::_assertPoolsRight($node, $plan);
        self::_session($node, static function (FOGSSH $ssh) use ($job, $plan, $alive): void {
            self::_assertCopyEnded($ssh, $plan);
            $files = new ImageMoveFiles($ssh, $alive);
            $path = self::_paths($plan, 'ftppath')['new'];
            $alive();
            if ($files->exists($path) && !$ssh->delete($path)) {
                throw self::_openProblem(_('The storage node could not delete all of it.'));
            }
            self::_query(
                'UPDATE imageMoveJobs SET imjNewGone = 1, imjReason = ?, imjPlan = ?, imjUpdated = NOW() WHERE imjID = ?',
                [$plan['why'], self::_encode(['short' => $plan['whyShort'] ?? null] + $plan), $job['imjID']]
            );
            self::_tidy($ssh, $files, $plan);
        });
    }

    /** The program of the node must not write in the folders of a job any more. */
    private static function _assertCopyEnded(FOGSSH $ssh, array $plan): void
    {
        if (!in_array($ssh->moveStatus($plan['token']), ['stopped', 'none'], true)) {
            throw self::_openProblem(_('The copy still runs, or the storage node does not say whether it runs.'));
        }
    }

    /**
     * Every check of a request, then the fence and the job in one transaction.
     * The caller holds the lock of the image files.
     *
     * @param int $previousID the failed job that this one replaces, 0 for none
     */
    private static function _start(Image $image, StorageNode $node, int $poolID, int $previousID): void
    {
        $imageID = (int)$image->get('id');
        $nodeID = (int)$node->get('id');
        $checked = self::_refusing(static function () use ($image, $node, $imageID, $nodeID, $poolID): array {
            self::_assertUsesNode($image, $node);
            self::_assertNotRefused($image);
            $pools = StoragePaths::movePools($imageID, $nodeID, $poolID);
            return self::_checkNode($image, $node, $pools);
        }, $node);
        self::$DB->retryTransaction(static function () use ($node, $imageID, $nodeID, $poolID, $previousID, $checked, $image): void {
            $plan = StoragePaths::pinCurrentMove($imageID, $nodeID, $poolID);
            $plan['from'] = StoragePaths::currentMovePool($nodeID, $plan['source']);
            $plan['to'] = StoragePaths::currentMovePool($nodeID, $poolID);
            if ($plan['from'] !== $checked['from'] || $plan['to'] !== $checked['to'] || $plan['path'] !== $image->get('path')) {
                throw self::_refusal(_('The image placement changed. Try again.'));
            }
            // pinCurrentMove() holds the row of the node, so no other request
            // is between this look and the commit.
            $other = self::_query(
                'SELECT 1 FROM imageMoveJobs WHERE imjNodeID = ? AND imjImageID <> ? AND imjState IN (?, ?, ?)'
                . " AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(imjPlan, '$.kind')), 'current') = 'current' LIMIT 1",
                [$nodeID, $imageID, self::QUEUED, self::COPYING, self::STAGED]
            )->fetchColumn();
            if (false !== $other) {
                throw self::_refusal(_('This storage node moves another image now. Try again when that move is done.'));
            }
            $previous = self::_query('SELECT imjID, imjState FROM imageMoveJobs WHERE imjImageID = ? FOR UPDATE', [$imageID])
                ->fetch(\PDO::FETCH_ASSOC);
            if ($previous && ((int)$previous['imjID'] !== $previousID || self::FAILED !== $previous['imjState'])) {
                throw self::_refusal(_('This image already has a move. Retry or cancel that one.'));
            }
            if ($previous) {
                self::_query('DELETE FROM imageMoveJobs WHERE imjID = ?', [$previousID]);
            }
            // _checkNode() refuses a start with any other result.
            $plan['snapins'] = self::SNAPINS_NONE;
            $plan['engine'] = $checked['engine'];
            $plan['address'] = (string)$node->get('ip');
            $plan['port'] = (int)$node->sshPort();
            $plan['server'] = $checked['server'];
            $plan['token'] = bin2hex(random_bytes(16));
            self::_query(
                'INSERT INTO imageMoveJobs (imjImageID, imjNodeID, imjPlan, imjStateAt, imjUser, imjCreated, imjUpdated)'
                . ' VALUES (?, ?, ?, NOW(), ?, NOW(), NOW())',
                [$imageID, $nodeID, self::_encode($plan), mb_substr((string)Audit::actor(), 0, 255)]
            );
            self::_audit(Audit::IMAGE_MOVE_REQUESTED, $imageID, $nodeID, $plan);
        });
    }

    /**
     * The checks of a request that ask the node. They leave nothing on it but
     * the empty folders of the moves.
     *
     * @param array $pools of StoragePaths::movePools()
     */
    private static function _checkNode(Image $image, StorageNode $node, array $pools): array
    {
        $nodeID = (int)$node->get('id');
        $relative = (string)$image->get('path');
        $server = ImageArchiveStore::serverDir((string)self::getSetting('FOG_UUID'));
        if ('' === $server) {
            throw self::_refusal(_('This FOG server has no ID, so it has no folder of its own in a storage pool. Run the FOG installer on this server first.'));
        }
        $snapins = StoragePaths::snapinFolders($nodeID);
        $answer = StoragePools::facts($node, array_merge([rtrim($pools['from']['path'], '/'), rtrim($pools['to']['path'], '/')], $snapins), true);
        // First: this one says what is wrong with a new pool.
        $state = StoragePools::state($pools['to'], $answer);
        if ('ready' !== $state['key']) {
            throw self::_poolProblem(trim(sprintf(
                _('The storage pool %1$s is not ready. Look at the Storage Pools tab of the storage node. %2$s'),
                $pools['to']['path'],
                StoragePools::whyText((string)$state['why'])
            )));
        }
        $from = StoragePaths::currentMovePool($nodeID, (int)$pools['from']['id']);
        $to = StoragePaths::currentMovePool($nodeID, (int)$pools['to']['id']);
        $roots = [
            'from' => self::_assertMounted($answer, $from), 'to' => self::_assertMounted($answer, $to), 'snapins' => self::_realSnapins($snapins, $answer)
        ];
        if (self::_hasSnapins(['from' => $from, 'to' => $to, 'path' => $relative], $roots)) {
            throw self::_poolProblem(...self::_snapinTexts());
        }
        return self::_session($node, static function (FOGSSH $ssh) use ($image, $relative, $server, $from, $to, $pools, $state, $roots): array {
            $files = new ImageMoveFiles($ssh, static function (): void {
            });
            if (!$ssh->hasMoveProgram()) {
                throw self::_refusal(_('The storage node cannot copy an image to another storage pool yet. Run the FOG installer on this storage node first.'));
            }
            $source = $files->folder($from['ftppath'], $relative);
            $target = $files->folder($to['ftppath'], $relative);
            $list = $files->exists($source) ? $files->listing($source) : [];
            if (null === $list) {
                throw self::_refusal(_('The folder of the image has a link, a special file or a name that FOG cannot move.'));
            }
            if (!array_filter($list)) {
                throw self::_refusal(_('The folder of the image has no files in its storage pool.'));
            }
            $need = ImageArchiveStore::withMargin((int)array_sum(array_column(array_filter($list), 0))) + (int)$pools['to']['minFree'];
            if (null === $state['free'] || $state['free'] < $need) {
                throw self::_poolProblem(sprintf(
                    _('The storage pool %1$s does not have enough free space for this image. The move needs %2$s.'),
                    $to['path'],
                    self::formatByteSize($need)
                ), _('The storage pool has too little free space for this image.'));
            }
            if ($files->exists($target)) {
                throw self::_poolProblem(sprintf(
                    _('Something is at %s already. Look at it, then move it away by hand.'),
                    $to['path'] . '/' . trim($relative, '/')
                ), _('The new storage pool already has something at the place of this image.'));
            }
            $folders = [];
            foreach (['from' => $from, 'to' => $to] as $side => $pool) {
                $moves = $files->moveFolder($pool['ftppath'], $server);
                $works = 'from' === $side ? $source : $files->nearest($target);
                // The shell names a folder by its path on the disk, not over SFTP.
                $folders[$side] = [
                    $pool['path'] . substr($moves, strlen($pool['ftppath'])),
                    $pool['path'] . substr($works, strlen($pool['ftppath']))
                ];
                if (!$ssh->currentMoveFilesystem(...$folders[$side])) {
                    throw self::_poolProblem(sprintf(_('The folders %1$s and %2$s are not on one filesystem, so FOG cannot move an image there.'), ...$folders[$side]));
                }
            }
            try {
                self::_assertNoMounts($ssh, ['from' => $from, 'to' => $to, 'path' => $relative, 'server' => $server], $roots);
            } catch (\RuntimeException $error) {
                throw self::_poolProblem($error->getMessage());
            }
            return ['from' => $from, 'to' => $to, 'server' => $server, 'engine' => (string)$image->get('engine')];
        });
    }

    /**
     * Has the old folder the snapins of a storage node? A move takes everything
     * in it along, so they would be gone from the place where the node looks
     * for them. A pool and a snapin folder can each be behind a link, so this
     * compares the real paths too.
     *
     * @param array $plan  from, path, and with a job its server and token
     * @param array $roots of _assertPoolsRight()
     *
     * @throws \RuntimeException when nobody can tell
     */
    private static function _hasSnapins(array $plan, array $roots): bool
    {
        $folders = [];
        foreach ([$plan['from']['path'], $plan['from']['ftppath'], $roots['from']] as $root) {
            $folders[] = $root . '/' . trim($plan['path'], '/');
            if (isset($plan['token'])) {
                // They can be in the folder that is aside.
                $folders[] = $root . substr(self::_paths($plan)['aside'], strlen($plan['from']['path']));
            }
        }
        $unread = null;
        foreach ($roots['snapins'] as $path => $real) {
            if (StoragePaths::isInFolders((string)$path, $folders) || (null !== $real && StoragePaths::isInFolders($real, $folders))) {
                return true;
            }
            $unread = null === $real ? (string)$path : $unread;
        }
        if (null !== $unread) {
            throw self::_poolProblem(
                sprintf(_('The storage node gives no answer about the snapin folder %s, so FOG cannot tell whether it is in the folder of the image.'), $unread),
                _('This image cannot be moved now.')
            );
        }
        return false;
    }

    /**
     * Where each snapin folder really is.
     *
     * @param string[] $snapins of StoragePaths::snapinFolders()
     * @param array    $answer  of StoragePools::facts()
     *
     * @return array<string, string|null> path => real path, the path itself for
     *         a folder that is not there or that the reader cannot ask for.
     *         Null: no answer
     */
    private static function _realSnapins(array $snapins, array $answer): array
    {
        $real = [];
        foreach ($snapins as $path) {
            $said = PoolReader::canAsk($path) ? ($answer['real'][$path] ?? null) : $path;
            $real[$path] = '' === $said ? $path : $said;
        }
        return $real;
    }

    /** @return array{0: string, 1: string} why the image does not move, and the text for a reader who may not see the node */
    private static function _snapinTexts(): array
    {
        return [
            _('The folder of the image also has the snapins of a storage node. FOG does not move it.'),
            _('This image cannot be moved now.')
        ];
    }

    /** After the switch: the old folder must stay when it has snapins. */
    private static function _assertNoSnapins(array $plan, array $roots): void
    {
        if (self::_hasSnapins($plan, $roots)) {
            throw self::_openProblem(
                _('FOG does not delete the old folder, because it also has the snapins of a storage node. Move them to another folder and change the snapin path of that storage node.')
            );
        }
    }

    /**
     * Has the old folder snapins now? A look that failed is UNKNOWN: nobody can
     * tell, so no text may say to delete the folder.
     *
     * @param array $roots of _assertPoolsRight()
     */
    private static function _snapinsNow(array $plan, array $roots): string
    {
        try {
            return self::_hasSnapins($plan, $roots) ? self::SNAPINS_HAS : self::SNAPINS_NONE;
        } catch (\PDOException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            return self::SNAPINS_UNKNOWN;
        }
    }

    /** Puts the result of a look in the plan and in the row. The page reads it there. */
    private static function _recordSnapins(array $job, array &$plan, string $snapins): void
    {
        if ($snapins !== ($plan['snapins'] ?? '')) {
            $plan['snapins'] = $snapins;
            self::_query('UPDATE imageMoveJobs SET imjPlan = ? WHERE imjID = ? AND imjState = ?', [self::_encode($plan), $job['imjID'], $job['imjState']]);
        }
    }

    /** _assertPoolsRight() for a job after the switch. It records what it says about snapins. */
    private static function _rootsAfterSwitch(array $job, array &$plan, StorageNode $node): array
    {
        try {
            $roots = self::_assertPoolsRight($node, $plan);
        } catch (\RuntimeException $error) {
            self::_recordSnapins($job, $plan, self::SNAPINS_UNKNOWN);
            throw $error;
        }
        self::_recordSnapins($job, $plan, self::_snapinsNow($plan, $roots));
        return $roots;
    }

    /**
     * The look of a cancel, for a job after the switch. It can take many
     * seconds. A failed one is UNKNOWN, also when the node has another address
     * now.
     */
    private static function _snapinsForCancel(array $plan, StorageNode $node): string
    {
        try {
            self::_assertAddress($node, $plan);
            return self::_snapinsNow($plan, self::_assertPoolsRight($node, $plan));
        } catch (\PDOException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            return self::SNAPINS_UNKNOWN;
        }
    }

    /**
     * What to do about snapins in the folders that stay, '' for nothing. It
     * reads the plan alone: the page asks each few seconds.
     *
     * @param bool $isShort True for a reader who may not see the node: no path
     */
    private static function _snapinsLeft(array $job, array $plan, bool $isShort): string
    {
        return !self::_isAfterSwitch($job) ? ''
            : self::_snapinsStay($plan['snapins'] ?? self::SNAPINS_UNKNOWN, array_column(self::_left($job, $plan), 'path'), $isShort);
    }

    /** Is the image in its new pool, and FOG has to look after the old folder? */
    private static function _isAfterSwitch(array $job): bool
    {
        return in_array($job['imjState'], [self::SWITCHED, self::RETIRING], true);
    }

    /**
     * @param string   $snapins a SNAPINS_ value
     * @param string[] $folders the folders that stay
     *
     * @return string '' for no snapins
     */
    private static function _snapinsStay(string $snapins, array $folders, bool $isShort = false): string
    {
        if (self::SNAPINS_NONE === $snapins) {
            return '';
        }
        if (self::SNAPINS_HAS !== $snapins) {
            if (1 !== count($folders)) {
                return _('FOG could not see whether one of these folders also has the snapins of a storage node. Do not delete them before you looked.');
            }
            return $isShort
                ? _('FOG could not see whether the old folder also has the snapins of a storage node. Do not delete it before you looked.')
                : sprintf(_('FOG could not see whether the folder %s also has the snapins of a storage node. Do not delete it before you looked.'), $folders[0]);
        }
        if (1 !== count($folders)) {
            return _('One of these folders also has the snapins of a storage node. Do not delete them. Move the snapins to another folder first, and change the snapin path of that storage node.');
        }
        return $isShort
            ? _('The old folder also has the snapins of a storage node. Do not delete it. Move the snapins to another folder first, and change the snapin path of that storage node.')
            : sprintf(
                _('The folder %s also has the snapins of a storage node. Do not delete it. Move the snapins to another folder first, and change the snapin path of that storage node.'),
                $folders[0]
            );
    }

    /**
     * Do both pools show their own disk now, and have both records the stored
     * paths? It asks the node each time.
     *
     * @throws \RuntimeException when not, or when nobody can tell
     *
     * @return array{from: string, to: string, snapins: array<string, string|null>}
     *         the real paths of the pools, and _realSnapins()
     */
    private static function _assertPoolsRight(StorageNode $node, array $plan): array
    {
        $snapins = StoragePaths::snapinFolders((int)$node->get('id'));
        $answer = StoragePools::facts($node, array_merge([$plan['from']['path'], $plan['to']['path']], $snapins), true);
        $roots = ['snapins' => self::_realSnapins($snapins, $answer)];
        foreach (['from', 'to'] as $side) {
            $pool = StoragePaths::currentMovePool((int)$node->get('id'), (int)$plan[$side]['id']);
            if ($pool['path'] !== $plan[$side]['path'] || $pool['ftppath'] !== $plan[$side]['ftppath']) {
                throw self::_openProblem(_('A storage pool changed during the move.'));
            }
            $roots[$side] = self::_assertMounted($answer, $pool);
        }
        return $roots;
    }

    /** @return string the real path of the pool */
    private static function _assertMounted(array $answer, array $pool): string
    {
        $facts = $answer['facts'][$pool['path']] ?? null;
        if (null === $facts || isset($facts['hung'])) {
            throw self::_poolProblem(trim(sprintf(
                _('The storage node gives no answer about the storage pool %1$s. %2$s'),
                $pool['path'],
                StoragePools::whyText(null === $facts ? (string)($answer['why'] ?? 'badanswer') : 'hung')
            )));
        }
        if ('' === $facts['realpath'] || strtolower((string)$facts['uuid']) !== strtolower($pool['uuid']) || !$facts['marks']) {
            throw self::_poolProblem(sprintf(
                _('The disk of the storage pool %s is not mounted, or it is another disk, or a .mntcheck file is missing.'),
                $pool['path']
            ));
        }
        return rtrim($facts['realpath'], '/');
    }

    /**
     * No mount point may be in the folders of a move, or above one in its pool.
     *
     * A pool has two names, and a mount can show at one of them only: the path
     * on the disk, and the path over SFTP that a rename and a delete use.
     *
     * @param array{from: string, to: string} $roots of _assertPoolsRight()
     * @param string                          $old   The folder with the old
     *                                               files, for the text. '' when
     *                                               they are still in use.
     */
    private static function _assertNoMounts(FOGSSH $ssh, array $plan, array $roots, string $old = ''): void
    {
        self::_orOnlyCopy($old, static function () use ($ssh, $plan, $roots): void {
            foreach (['from', 'to'] as $side) {
                $alias = @$ssh->sftp_realpath($plan[$side]['ftppath']);
                if (!is_string($alias) || '/' !== substr($alias, 0, 1)) {
                    throw new \RuntimeException(sprintf(_('The storage node did not say which folder %s is.'), $plan[$side]['ftppath']));
                }
                foreach (array_unique([$roots[$side], rtrim($alias, '/')]) as $root) {
                    $ssh->assertCurrentMoveMounts($root, $root . '/' . trim($plan['path'], '/'));
                    $ssh->assertCurrentMoveMounts($root, $root . '/.chunks/' . $plan['server'] . '/move');
                }
            }
        });
    }

    /** The disk of the new pool must take a write. A dead one can answer each look from memory. */
    private static function _assertNewWrites(FOGSSH $ssh, ImageMoveFiles $files, array $plan, string $old): void
    {
        self::_orOnlyCopy($old, static function () use ($ssh, $files, $plan): void {
            $files->moveFolder($plan['to']['ftppath'], $plan['server']);
            $ssh->assertCurrentMoveWrites(self::_paths($plan)['probe']);
        });
    }

    /** Runs a check. When it fails, the text also says that these files can be the only copy. */
    private static function _orOnlyCopy(string $old, callable $check): void
    {
        try {
            $check();
        } catch (\RuntimeException $error) {
            if ('' === $old) {
                throw $error;
            }
            $text = _('%1$s The folder %2$s can be the only copy. Do not delete it.');
            throw self::_poolProblem(sprintf($text, $error->getMessage(), $old), sprintf($text, self::_shortText($error), $old));
        }
    }

    /**
     * Is the new folder right now? The caller knows that the pools are right.
     * No old folder goes without this answer.
     *
     * @param string $old       The folder with the old files, for the text.
     * @param bool   $isStarted The delete of that folder has begun.
     *
     * @throws \RuntimeException when the new folder is missing
     *
     * @return bool false when it changed
     */
    private static function _isNewRight(ImageMoveFiles $files, array $plan, string $old, bool $isStarted = false): bool
    {
        $look = $files->look($plan['to']['ftppath'], $plan['path'], $plan['files']);
        if (ImageMoveFiles::MISSING === $look) {
            throw self::_openProblem(trim(sprintf(
                _('The new files are missing. The folder %1$s can be the only copy. Do not delete it. %2$s'),
                $old,
                $isStarted ? _('This folder can be incomplete.') : ''
            )), self::NEW_MISSING);
        }
        return ImageMoveFiles::RIGHT === $look;
    }

    /** Why a move cannot switch any more, as the database knows it. '' for nothing. */
    private static function _changed(array $job, array $plan): string
    {
        $image = self::_query(
            'SELECT imageGeneration, imagePath, imageEngine, imageDataState FROM images WHERE imageID = ?',
            [$job['imjImageID']]
        )->fetch(\PDO::FETCH_ASSOC);
        if ($image && (int)$image['imageGeneration'] !== $plan['generation']) {
            return _('A new capture came in. Retry the move.');
        }
        if (!$image || (string)$image['imagePath'] !== $plan['path']) {
            return _('The path of the image changed during the move.');
        }
        if ((string)$image['imageEngine'] !== $plan['engine'] || 0 !== (int)$image['imageDataState']) {
            return _('The imaging engine of the image changed during the move.');
        }
        $pools = array_column(StoragePaths::poolRows((int)$job['imjNodeID'], false), null, 'id');
        foreach (['from', 'to'] as $side) {
            $pool = $pools[$plan[$side]['id']] ?? null;
            if (null === $pool || rtrim($pool['path'], '/') !== $plan[$side]['path'] || rtrim($pool['ftppath'], '/') !== $plan[$side]['ftppath']) {
                return _('The path of a storage pool changed during the move.');
            }
        }
        return '';
    }

    /** Does something read or write the files of this image on this node now? */
    private static function _isInUse(int $imageID, int $nodeID): bool
    {
        if (ImageSource::isLanding($imageID)) {
            return true;
        }
        $ids = array_merge([$imageID], array_column(WimEdition::editionsOf(new Image($imageID)), 'id'));
        $in = implode(',', array_fill(0, count($ids), '?'));
        if (false !== self::_query(
            "SELECT 1 FROM tasks WHERE taskImageID IN ($in) AND taskNFSMemberID = ? AND taskStateID = ? LIMIT 1",
            array_merge($ids, [$nodeID, self::getProgressState()])
        )->fetchColumn()) {
            return true;
        }
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        return false !== self::_query(
            "SELECT 1 FROM multicastSessions WHERE msImage IN ($in) AND msSenderNode = ? AND msState IN ("
            . implode(',', array_fill(0, count($states), '?')) . ') LIMIT 1',
            array_merge($ids, [$nodeID], $states)
        )->fetchColumn();
    }

    /** Can another FOG server have files in the old pool? */
    private static function _isPoolShared(FOGSSH $ssh, ImageMoveFiles $files, array $plan): bool
    {
        $root = $plan['from']['ftppath'];
        if ($files->hasOtherServer($root, $plan['server'])) {
            return true;
        }
        $machine = ImageArchiveStore::remoteMachineId($ssh);
        if ('' === $machine) {
            throw self::_openProblem(_('The machine ID of the storage node cannot be read.'));
        }
        $isClaimed = null !== ImageArchiveStore::remoteClaimedBy($ssh, $root, $plan['server'], $machine);
        // An owner file that cannot be read counts as a claim. This throws when
        // the session is gone, so no answer is not a claim.
        $files->exists($root);
        return $isClaimed;
    }

    /** Who else needs the old folder. It throws when nobody can tell. */
    private static function _userOfOld(array $job, array $plan, StorageNode $node): ?array
    {
        return FileDeleter::movedFolderUser(
            $plan['path'],
            (int)$node->get('storagegroupID'),
            (object)[
                'id' => (int)$node->get('id'), 'name' => $node->get('name'), 'ip' => $node->get('ip'), 'sshport' => (int)$node->get('sshport'),
                'ftppath' => $plan['from']['ftppath'], 'poolRoot' => $plan['from']['path']
            ],
            ['imageID' => (int)$job['imjImageID'], 'nodeID' => (int)$job['imjNodeID'], 'poolID' => $plan['target'], 'destination' => $plan['to']]
        );
    }

    /** The check state of the copy in the new pool. The transaction of the switch calls it. */
    private static function _markCheck(int $imageID, int $nodeID, array $plan): void
    {
        $manager = new ImageVerificationManager();
        $row = $manager->currentRow($imageID, $nodeID);
        if ('full' === $plan['manifest'] && $row && ImageIntegrity::VERIFIED === $row['state'] && $row['generation'] === $plan['generation']) {
            return;
        }
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') > 0 && (int)(new Image($imageID))->get('isEnabled')) {
            $manager->markRepairing($imageID, $nodeID, $plan['generation'], false);
            return;
        }
        // No service would end a Pending.
        $manager->markDue($imageID, $nodeID);
        $manager->record($imageID, $nodeID, ['state' => ImageIntegrity::NOT_VERIFIED, 'generation' => $plan['generation']]);
    }

    /**
     * The move did not work. The image stays where it is recorded.
     *
     * @param string|null $short The text for a reader who may not see the
     *                           storage node, null when all may read $why
     */
    private static function _fail(array $job, array $plan, string $why, ?string $short = null): void
    {
        self::$DB->retryTransaction(static function () use ($job, $plan, $why, $short): void {
            StoragePaths::releaseCurrentMove((int)$job['imjImageID'], (int)$job['imjNodeID']);
            $texts = ['why' => $why, 'whyShort' => $short ?? $why, 'short' => $short ?? $why];
            self::_store($job, self::FAILED, ['imjReason' => $why, 'imjPlan' => self::_encode($texts + $plan)]);
            self::_audit(Audit::IMAGE_MOVE_FAILED, (int)$job['imjImageID'], (int)$job['imjNodeID'], $plan, $why);
        });
        self::_log($job, $why);
    }

    /** Ends a move after the switch and leaves the old files. It touches no file. */
    private static function _keep(array $job, array $plan, string $folder, string $why): void
    {
        // The look of this step is in the plan.
        $stays = self::_snapinsStay($plan['snapins'], [$folder]);
        $text = sprintf(_('%1$s The old files stay in %2$s.'), $why, $folder)
            . ((int)$job['imjDeleting'] ? ' ' . _('This folder can be incomplete.') : '')
            . ' ' . ('' !== $stays ? $stays : _('Check that the image deploys and that no other image uses the folder. Then delete the folder by hand.'));
        self::$DB->retryTransaction(static function () use ($job, $plan, $text): void {
            self::_end($job, $plan, Audit::IMAGE_MOVE_KEPT, $text);
        });
        self::_log($job, $text);
    }

    /** The move is complete, and FOG has no old files. */
    private static function _done(array $job, array $plan, FOGSSH $ssh, ImageMoveFiles $files, bool $isOldThere = false): void
    {
        self::$DB->retryTransaction(static function () use ($job, $plan): void {
            self::_end($job, $plan, Audit::IMAGE_MOVE_COMPLETED);
        });
        if ($isOldThere) {
            self::_log($job, sprintf(_('The move is done. A new folder is at %s. FOG did not make it, and leaves it.'), self::_paths($plan)['old']));
        }
        // What stays is empty or has no image file, so a failure is no failure.
        try {
            self::_tidy($ssh, $files, $plan);
        } catch (\RuntimeException $error) {
            self::_log($job, $error->getMessage());
        }
    }

    /**
     * Removes the folder of the job, and the folders of the moves when they are
     * empty. Another job of the node can need them, so it makes them again.
     */
    private static function _tidy(FOGSSH $ssh, ImageMoveFiles $files, array $plan): void
    {
        $paths = self::_paths($plan, 'ftppath');
        foreach ([$paths['probe'], dirname($paths['new']), dirname($paths['aside'])] as $folder) {
            @$ssh->sftp_rmdir($folder);
        }
        $files->removeJob($plan['token']);
    }

    private static function _stop(StorageNode $node, string $token): void
    {
        try {
            self::_session($node, static function (FOGSSH $ssh) use ($token): void {
                $ssh->stopMove($token);
            }, self::STOP_LIMIT);
        } catch (\RuntimeException $error) {
            // Then the copy runs to its end, and nobody reads its result.
        }
    }

    /**
     * The folders of a move: `new` the copy, `target` the image path in the new
     * pool, `probe` the folder of a test write there, `old` the image path in the
     * old pool, `aside` the old folder with its private name.
     *
     * @param string $of path: on the disk of the node; ftppath: over SFTP
     */
    private static function _paths(array $plan, string $of = 'path'): array
    {
        $relative = '/' . trim($plan['path'], '/');
        $moves = '/.chunks/' . $plan['server'] . '/move/' . $plan['token'];
        return [
            'new' => $plan['to'][$of] . $moves . '-new',
            'target' => $plan['to'][$of] . $relative,
            'probe' => $plan['to'][$of] . $moves . '-probe',
            'old' => $plan['from'][$of] . $relative,
            'aside' => $plan['from'][$of] . $moves . '-old',
        ];
    }

    /**
     * The folders that a cancel can leave, from the row alone: the node can be off.
     *
     * @return list<array{path: string, incomplete: bool}>
     */
    private static function _left(array $job, array $plan): array
    {
        $paths = self::_paths($plan);
        $isStarted = 1 === (int)$job['imjDeleting'];
        $names = [
            self::QUEUED => [],
            self::COPYING => ['new'],
            self::STAGED => ['new', 'target'],
            self::FAILED => (int)$job['imjNewGone'] ? ['target'] : ['new', 'target'],
            self::SWITCHED => ['old'],
            self::RETIRING => $isStarted ? ['aside'] : ['old', 'aside'],
        ][$job['imjState']] ?? ['new', 'target', 'old', 'aside'];
        return array_map(static function (string $name) use ($paths, $isStarted): array {
            return ['path' => $paths[$name], 'incomplete' => $isStarted];
        }, $names);
    }

    /**
     * A name for what a cancel or a retry does now: the job, the pool that the
     * image keeps, and the folders that can stay. Two states with the same name
     * mean the same to the user. What the last look said about snapins is not
     * in it: a click must not be refused for that, and a cancel looks again.
     */
    private static function _shown(array $job, array $plan): string
    {
        return md5((string)json_encode([(int)$job['imjID'], self::_isAfterSwitch($job), self::_left($job, $plan)]));
    }

    /** The caller holds the locks, so the move cannot change after this. */
    private static function _assertShown(array $job, array $plan, ?string $shown): void
    {
        if (null !== $shown && self::_shown($job, $plan) !== $shown) {
            throw self::_refusal(_('The move has changed. Look at its state again.'));
        }
    }

    /** What a cancel says about the folders of _left(). */
    private static function _leftText(array $job, array $plan, bool $isShort = false): string
    {
        $left = self::_left($job, $plan);
        if ([] === $left) {
            return '';
        }
        $folders = implode(', ', array_column($left, 'path'));
        $isOne = 1 === count($left);
        if (!self::_isAfterSwitch($job)) {
            return sprintf(
                $isOne ? _('Files can stay in: %s. FOG does not use them. Delete the folder by hand if it is there.')
                    : _('Files can stay in: %s. FOG does not use them. Delete each of these folders by hand if it is there.'),
                $folders
            );
        }
        $next = self::_snapinsLeft($job, $plan, $isShort);
        if ('' === $next) {
            $next = $isOne ? _('Check that the image deploys and that no other image uses the folder. Then delete the folder by hand.')
                : _('Check that the image deploys and that no other image uses these folders. Then delete each of these folders by hand if it is there.');
        }
        return sprintf(_('The old files can stay in: %s.'), $folders)
            . (1 === (int)$job['imjDeleting'] ? ' ' . _('This folder can be incomplete.') : '')
            . ' ' . $next;
    }

    /** @return array{0: string, 1: ?string} $why and $short of _fail() */
    private static function _resultTexts(array $result): array
    {
        if ('copied' === $result['state'] && 'mismatch' === $result['manifest']) {
            return [_('The files do not match the check that Image Verify recorded. Run Verify Image.'), null];
        }
        $texts = [
            'plan' => _('The storage node could not start the copy. Check that the new storage pool is mounted.'),
            'read' => _('The storage node could not read a file of the image. Check the disk of the old storage pool.'),
            'reread' => _('The storage node could not read the copy again. Check the disk of the new storage pool.'),
            'write' => _('The storage node could not write the copy. Check the disk of the new storage pool and its free space.'),
            'type' => _('The folder of the image has a link or a special file.'),
            'sync' => _('The storage node could not write the copy to the disk. Check the disk of the new storage pool.'),
            'compare' => _('The copy was not the same as the files of the image. Check both disks.'),
            'stopped' => _('The copy was stopped.'),
        ];
        if ('failed' !== $result['state'] || !isset($texts[$result['reason']])) {
            return [_('The storage node gave a result that FOG cannot use. Run the FOG installer on this storage node, then retry the move.'), null];
        }
        // The others say how a pool is.
        $isOpen = in_array($result['reason'], ['type', 'stopped'], true);
        return [$texts[$result['reason']], $isOpen ? null : self::_noPoolText()];
    }

    /**
     * Runs work in an SSH session of its own, never the shared one.
     *
     * @return mixed what the work returns
     */
    private static function _session(StorageNode $node, callable $work, int $limit = StoreId::LIMIT)
    {
        $ssh = clone self::$FOGSSH;
        $ssh->limit = $limit;
        // For the TCP connection alone. Its usual end is 30 seconds.
        $ssh->timeout = min(30, $limit);
        if (!$node->sftpConnect($ssh)) {
            $text = _('The storage node could not be reached for the move.');
            // The full text can have the address of the node.
            throw self::_poolProblem($ssh->failureText($text), $text);
        }
        try {
            return $work($ssh);
        } finally {
            $ssh->disconnect();
        }
    }

    /** The image and the node, when the user may move this image there. */
    private static function _seen(int $imageID, int $nodeID): array
    {
        self::_assertMain();
        Authorization::assertPermission('image.edit');
        $image = new Image($imageID);
        $node = new StorageNode($nodeID);
        if (!$image->isValid() || !$node->isValid() || !Authorization::objectInScope('image', $imageID)
            || !self::isPlaceSeen($imageID, $nodeID)
        ) {
            throw new \RuntimeException(_('The image or storage node was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        return [$image, $node];
    }

    /** A cancel does not ask this: the groups of the image can change during a move. */
    private static function _assertUsesNode(Image $image, StorageNode $node): void
    {
        [$groups] = StoragePools::groupsAndMaster((int)$image->get('id'));
        if (!in_array((int)$node->get('storagegroupID'), $groups, true)) {
            throw self::_refusal(_('The image does not use this storage node.'));
        }
    }

    /** The job of an image, for a user who may start it: [job, plan, image, node]. */
    private static function _held(int $imageID): array
    {
        self::_assertMain();
        Authorization::assertPermission('image.edit');
        if (!Authorization::objectInScope('image', $imageID)) {
            throw new \RuntimeException(_('The image or storage node was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        [$job, $plan] = self::_read($imageID);
        // The same answer as for no job, so nobody can tell that one is there.
        if (!self::isPlaceSeen($imageID, (int)$job['imjNodeID'])) {
            throw self::_noMove();
        }
        return array_merge([$job, $plan], self::_seen($imageID, (int)$job['imjNodeID']));
    }

    private static function _read(int $imageID): array
    {
        $id = self::_query('SELECT imjID FROM imageMoveJobs WHERE imjImageID = ?', [$imageID])->fetchColumn();
        $job = false === $id ? null : self::_job((int)$id);
        if (null === $job) {
            throw self::_noMove();
        }
        return [$job, self::_plan($job)];
    }

    private static function _noMove(): \RuntimeException
    {
        return self::_refusal(_('This image has no move.'));
    }

    /** A job that the user may not see refuses a start, and the text does not say that it is there. */
    private static function _assertNoHiddenJob(int $imageID): void
    {
        $nodeID = self::_query('SELECT imjNodeID FROM imageMoveJobs WHERE imjImageID = ?', [$imageID])->fetchColumn();
        if (false !== $nodeID && !self::isPlaceSeen($imageID, (int)$nodeID)) {
            self::logFaultOnce(sprintf(
                '%s: a start was refused. Image %d has a move on storage node %d already, and the user may not see that node.',
                self::LABEL,
                $imageID,
                $nodeID
            ));
            throw self::_refusal(_('This image cannot be moved now.'));
        }
    }

    private static function _assertNotRefused(Image $image): void
    {
        // First: the refusals of the image tell of a move too.
        self::_assertNoHiddenJob((int)$image->get('id'));
        Image::assertNotReserved((string)$image->get('path'));
        $refusals = ImageEngineChange::databaseRefusals($image, false, 'move');
        if ($refusals) {
            throw self::_refusal(implode(' ', array_column($refusals, 'text')));
        }
        // An image path from before this rule can have the folder of a sync
        // item in it. The move would take that folder away.
        $why = SyncPathRules::overlapReason((string)$image->get('path'), SyncPath::itemEntries(SyncPath::others()));
        if (null !== $why) {
            throw self::_refusal($why);
        }
    }

    private static function _lock(int $imageID, StorageNode $node, string $root, string $relative): callable
    {
        $release = StorageNode::lockImageFiles($imageID, (string)$node->get('ip'), $root . '/' . trim($relative, '/'), 0);
        if ($release === null) {
            throw self::_refusal(_('Another operation is using the image files. Try again.'));
        }
        return $release;
    }

    /** The pool with the folder that a step changes. The lock of the image covers the other one. */
    private static function _lockRoot(array $job, array $plan): string
    {
        return $plan[self::STAGED === $job['imjState'] ? 'to' : 'from']['ftppath'];
    }

    private static function _refusal(string $text): \RuntimeException
    {
        return new \RuntimeException($text, HTTPResponseCodes::HTTP_CONFLICT);
    }

    /**
     * A fault of a pool or its node. StoragePaths::screenText() gives $short to
     * a reader who may not see the node, and the full text to the fault log.
     *
     * @param string $short '' for a pool that cannot be used
     */
    private static function _poolProblem(string $text, string $short = ''): \RuntimeException
    {
        return new \RuntimeException($text, 0, new \RuntimeException('' === $short ? self::_noPoolText() : $short));
    }

    /** A fault that every reader of the job may read: it has no fact of a pool, and no text of the node. */
    private static function _openProblem(string $text, int $code = 0): \RuntimeException
    {
        return new \RuntimeException($text, $code, new \RuntimeException($text));
    }

    /** What a reader who may not see the storage node gets for a fault that has no text for them. */
    private static function _noPoolText(): string
    {
        return _('The storage pool cannot be used now.');
    }

    private static function _shortText(\Throwable $error): string
    {
        return StoragePaths::shortText($error) ?? self::_noPoolText();
    }

    /**
     * A check that could not be made refuses the request, with its own text.
     *
     * @param StorageNode|null $node The node of a start, for screenText()
     *
     * @return mixed what the work returns
     */
    private static function _refusing(callable $work, ?StorageNode $node = null)
    {
        try {
            return $work();
        } catch (\PDOException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            if (0 !== $error->getCode()) {
                throw $error;
            }
            throw self::_refusal($node ? StoragePaths::screenText($error, $node) : $error->getMessage());
        }
    }

    private static function _assertPools(int $nodeID, array $plan): void
    {
        self::_refusing(static function () use ($nodeID, $plan): void {
            if (StoragePaths::currentMovePool($nodeID, $plan['source'], true) !== $plan['from']
                || StoragePaths::currentMovePool($nodeID, $plan['target'], true) !== $plan['to']
            ) {
                throw self::_refusal(_('A storage pool changed during the move.'));
            }
        });
    }

    /**
     * Stores the state of a job. The time of the state changes with the state.
     *
     * @param array $more column => value
     */
    private static function _store(array $job, string $state, array $more = []): void
    {
        $more += ['imjReason' => null];
        $sets = array_map(static function (string $column): string {
            return $column . ' = ?';
        }, array_keys($more));
        if ($job['imjState'] !== $state) {
            $sets[] = 'imjStateAt = NOW()';
        }
        self::_query(
            'UPDATE imageMoveJobs SET imjState = ?, imjUpdated = NOW(), ' . implode(', ', $sets) . ' WHERE imjID = ?',
            array_merge([$state], array_values($more), [$job['imjID']])
        );
    }

    /** One audit row, and the job goes. */
    private static function _end(array $job, array $plan, string $type, string $text = ''): void
    {
        self::_audit($type, (int)$job['imjImageID'], (int)$job['imjNodeID'], $plan, $text);
        self::_query('DELETE FROM imageMoveJobs WHERE imjID = ?', [$job['imjID']]);
    }

    private static function _job(int $id): ?array
    {
        $row = self::_query('SELECT *, TIMESTAMPDIFF(SECOND, imjStateAt, NOW()) AS age FROM imageMoveJobs WHERE imjID = ?', [$id])
            ->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function _plan(array $job): array
    {
        return json_decode($job['imjPlan'], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function _encode(array $plan): string
    {
        return json_encode($plan, JSON_THROW_ON_ERROR);
    }

    private static function _log(array $job, string $text): void
    {
        FileDeleter::outall(sprintf(' * ' . _('Move of image %1$d on storage node %2$d: %3$s'), $job['imjImageID'], $job['imjNodeID'], $text));
    }

    private static function _audit(string $type, int $imageID, int $nodeID, array $plan, string $text = ''): void
    {
        $row = [
            'type' => $type, 'subjectType' => 'image', 'subjectID' => $imageID,
            'subjectLabel' => (string)(new Image($imageID))->get('name'),
            'permission' => 'image.edit', 'outcome' => Audit::ALLOWED, 'renderable' => 1,
            // lastKept() reads the start of it.
            'text' => trim(sprintf('Node %d, pool %d to %d. %s', $nodeID, $plan['source'], $plan['target'], $text)),
        ];
        if (!in_array($type, [Audit::IMAGE_MOVE_REQUESTED, Audit::IMAGE_MOVE_CANCELED], true)) {
            $row['createdBy'] = Audit::MACHINE_ACTOR;
            $row['authSource'] = Audit::SOURCE_FILE_DELETER;
        }
        if (!Audit::record($row)) {
            throw self::_openProblem(_('The move audit entry could not be stored.'));
        }
    }

    private static function _connectionID(\PDO $connection): string
    {
        $query = $connection->query('SELECT CONNECTION_ID()');
        $id = (string)$query->fetchColumn();
        $query->closeCursor();
        return $id;
    }

    /** @return \PDOStatement */
    private static function _query(string $sql, array $args)
    {
        $query = self::$DB->link()->prepare($sql);
        $query->execute($args);
        return $query;
    }

    private static function _assertMain(): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('A move must be started on the main server.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
    }

    /** Archive choices use the same visibility rule as Current Move. */
    public static function archiveChoices(int $imageID): array
    {
        $choices = [];
        $bindings = (new ImageArchiveManager())->archiveMoveBindings($imageID);
        if (!$bindings) {
            return [];
        }
        foreach (self::_places($imageID) as $place) {
            if (!$place['enabled']) {
                continue;
            }
            $nodeID = $place['id'];
            $sources = [];
            foreach ($bindings[$nodeID] ?? [] as $pool) {
                try {
                    $store = StoragePaths::archiveStore($nodeID, $pool, false, false, true);
                    $sources[$store['poolID'] ?? 0] = $store['path'];
                } catch (\RuntimeException $error) {
                    if ($error instanceof \PDOException) {
                        throw $error;
                    }
                }
            }
            $pools = [];
            try {
                $pools[0] = StoragePaths::archiveStore($nodeID, null)['path'];
            } catch (\RuntimeException $error) {
                if ($error instanceof \PDOException) {
                    throw $error;
                }
            }
            foreach ($sources ? StoragePaths::archivePoolCandidates([$nodeID]) : [] as $pool) {
                try {
                    $target = StoragePaths::archiveStore($nodeID, (int)$pool['snpID']);
                    $pools[$target['poolID'] ?? 0] = $target['path'];
                } catch (\RuntimeException $error) {
                    if ($error instanceof \PDOException) {
                        throw $error;
                    }
                }
            }
            foreach ($sources as $source => $path) {
                $targets = [];
                foreach ($pools as $id => $targetPath) {
                    if ($id !== $source) {
                        $targets[] = ['id' => $id, 'path' => $targetPath];
                    }
                }
                if ($targets) {
                    $choices[] = ['nodeID' => $nodeID, 'name' => $place['name'],
                        'source' => ['id' => $source, 'path' => $path], 'targets' => $targets];
                }
            }
        }
        return $choices;
    }

    private static function _requestArchives(int $imageID, int $nodeID, int $source, int $target): void
    {
        [$image, $node] = self::_seen($imageID, $nodeID);
        self::_assertUsesNode($image, $node);
        self::_refusing(static function () use ($imageID, $nodeID, $source, $target): void {
            self::$DB->retryTransaction(static function () use ($imageID, $nodeID, $source, $target): void {
                self::_lockArchiveImage($imageID);
                if (false === self::_query(
                    'SELECT ngmID FROM nfsGroupMembers WHERE ngmID = ? AND ngmIsExternal = 0 FOR UPDATE',
                    [$nodeID]
                )->fetchColumn()) {
                    throw self::_refusal(_('The archive move needs a native storage node.'));
                }
                if (false !== self::_query('SELECT imjID FROM imageMoveJobs WHERE imjImageID = ? FOR UPDATE', [$imageID])->fetchColumn()) {
                    throw self::_refusal(_('This image already has a move. Retry or cancel that one.'));
                }
                $stores = StoragePaths::archiveMoveStores($nodeID, $source, $target);
                $plan = ['kind' => self::ARCHIVES, 'source' => $source, 'target' => $target,
                    'copied' => [], 'proved' => [], 'new' => [], 'retire' => [], 'sequence' => 0, 'work' => null] + $stores;
                if (!self::_archiveRowsAt($imageID, $nodeID, $stores['from']['poolID'])) {
                    throw self::_refusal(_('There are no archived generations in this source pool.'));
                }
                self::_query(
                    'INSERT INTO imageMoveJobs (imjImageID, imjNodeID, imjPlan, imjStateAt, imjUser, imjCreated, imjUpdated)'
                    . ' VALUES (?, ?, ?, NOW(), ?, NOW(), NOW())',
                    [$imageID, $nodeID, self::_encode($plan), mb_substr((string)Audit::actor(), 0, 255)]
                );
                self::_audit(Audit::IMAGE_MOVE_REQUESTED, $imageID, $nodeID, $plan, _('Archived generations'));
            });
        }, $node);
    }

    private static function _lockArchiveImage(int $imageID): void
    {
        if (false === self::_query('SELECT imageID FROM images WHERE imageID = ? FOR UPDATE', [$imageID])->fetchColumn()) {
            throw self::_refusal(_('The image was not found.'));
        }
    }

    /** Archived rows in one resolved binding, keyed by their durable row identity. */
    private static function _archiveRowsAt(int $imageID, int $nodeID, ?int $poolID): array
    {
        $rows = [];
        foreach ((new ImageArchiveManager())->lockArchiveMoveRows($imageID, $nodeID) as $row) {
            if ('archived' !== $row['iaState']) {
                continue;
            }
            $binding = isset($row['iaPathID']) ? (int)$row['iaPathID'] : null;
            if ($binding !== $poolID && (null !== $poolID || null !== StoragePaths::archiveStore($nodeID, $binding, false, false, true)['poolID'])) {
                continue;
            }
            $rows[(int)$row['iaID']] = $row;
        }
        return $rows;
    }

    private static function _lockedArchiveJob(int $id, int $imageID): ?array
    {
        self::_lockArchiveImage($imageID);
        $row = self::_query('SELECT * FROM imageMoveJobs WHERE imjID = ? FOR UPDATE', [$id])->fetch(\PDO::FETCH_ASSOC);
        return $row && self::ARCHIVES === (self::_plan($row)['kind'] ?? null) ? $row : null;
    }

    private static function _archiveSave(array $job, string $state, array $plan, ?string $reason = null): void
    {
        self::_store($job, $state, ['imjPlan' => self::_encode($plan), 'imjReason' => $reason]);
    }

    private static function _changeArchiveJob(array $initial, ?string $shown, bool $cancel): void
    {
        self::$DB->retryTransaction(static function () use ($initial, $shown, $cancel): void {
            $job = self::_lockedArchiveJob((int)$initial['imjID'], (int)$initial['imjImageID']);
            if (null === $job) {
                throw self::_noMove();
            }
            $plan = self::_plan($job);
            if (null !== $shown && self::_archiveShown($job, $plan) !== $shown) {
                throw self::_refusal(_('The move has changed. Look at its state again.'));
            }
            $plan['work'] = null;
            if (!$cancel) {
                if (self::FAILED !== $job['imjState']) {
                    throw self::_refusal(_('Only a move that failed can start again.'));
                }
                self::_archiveSave($job, !empty($plan['canceled']) ? self::CANCELED
                    : (!empty($plan['switched']) ? self::SWITCHED : self::QUEUED), $plan);
                return;
            }
            if (!empty($plan['switched']) || !empty($plan['canceled']) || !$plan['new']) {
                self::_end($job, $plan, Audit::IMAGE_MOVE_CANCELED, _('The recorded archive pool is kept.'));
                return;
            }
            $plan['canceled'] = true;
            self::_archiveSave($job, self::CANCELED, $plan);
        });
    }

    /** Main-server assignment. The signed endpoint supplies only owned node IDs. */
    public static function archiveTake(array $nodeIDs): ?array
    {
        self::_assertMain();
        $nodeIDs = self::positiveIntIds($nodeIDs);
        if (!$nodeIDs) {
            return null;
        }
        $jobs = self::_query(
            'SELECT imjID, imjImageID FROM imageMoveJobs WHERE imjNodeID IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ') AND imjState <> ?'
            . " AND JSON_UNQUOTE(JSON_EXTRACT(imjPlan, '$.kind')) = ? ORDER BY imjUpdated, imjID",
            array_merge(array_values($nodeIDs), [self::FAILED, self::ARCHIVES])
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($jobs as $candidate) {
            $work = self::$DB->retryTransaction(static function () use ($candidate, $nodeIDs): ?array {
                $job = self::_lockedArchiveJob((int)$candidate['imjID'], (int)$candidate['imjImageID']);
                if (null === $job || !in_array((int)$job['imjNodeID'], $nodeIDs, true) || self::FAILED === $job['imjState']) {
                    return null;
                }
                return self::_archiveAssignment($job);
            });
            if (null !== $work) {
                return $work;
            }
        }
        return null;
    }

    private static function _archiveAssignment(array $job): ?array
    {
        $plan = self::_plan($job);
        $imageID = (int)$job['imjImageID'];
        $nodeID = (int)$job['imjNodeID'];
        try {
            $stores = StoragePaths::archiveMoveStores($nodeID, $plan['source'], $plan['target']);
            if ($stores !== ['from' => $plan['from'], 'to' => $plan['to']]) {
                throw self::_refusal(_('A storage pool changed during the move.'));
            }
        } catch (\RuntimeException $error) {
            if ($error instanceof \PDOException) {
                throw $error;
            }
            self::_archiveSave($job, $job['imjState'], $plan, _('The recorded archive pools are unavailable or have changed.'));
            return null;
        }
        $state = $job['imjState'];
        $retiring = !empty($plan['switched']);
        $canceled = !empty($plan['canceled']);
        $rows = self::_archiveRowsAt($imageID, $nodeID, $stores[$retiring ? 'to' : 'from']['poolID']);
        $work = $plan['work'];
        if (null !== $work && !isset($rows[$work['row']])) {
            $work = $plan['work'] = null;
        }
        if (null === $work) {
            $next = $retiring ? array_intersect_key($plan['retire'], $rows)
                : ($canceled ? array_intersect_key($plan['new'], $rows) : array_diff_key($rows, $plan['copied']));
            $step = $retiring ? 'retire' : ($canceled ? 'discard' : 'inspect');
            if (!$next) {
                if ($retiring || $canceled || !$rows) {
                    self::_end($job, $plan, $canceled ? Audit::IMAGE_MOVE_CANCELED : Audit::IMAGE_MOVE_COMPLETED);
                    return null;
                }
                foreach ($rows as $item) {
                    if ((int)$item['held']) {
                        $plan['proved'] = [];
                        self::_archiveSave($job, self::STAGED, $plan, _('Waiting for a historical deployment or restore to finish.'));
                        return null;
                    }
                }
                $next = array_diff_key($rows, $plan['proved']);
                if (!$next) {
                    self::_switchArchives($job, $plan, $rows);
                    return null;
                }
                $step = 'verify';
            }
            $row = (int)array_key_first($next);
            if ('inspect' === $step && isset($plan['prepared'][$row])) {
                $step = 'copy';
            }
            if (in_array($step, ['retire', 'discard'], true) && (int)$rows[$row]['held']) {
                self::_archiveSave($job, $state, $plan, _('Waiting for a historical deployment or restore to finish.'));
                return null;
            }
            $work = ['row' => $row, 'generation' => (int)$rows[$row]['iaGeneration'], 'step' => $step];
            $plan['work'] = $work;
            ++$plan['sequence'];
            if (!$retiring && !$canceled) {
                $state = 'verify' === $step ? self::STAGED : self::COPYING;
            }
        }
        self::_archiveSave($job, $state, $plan);
        return ['id' => (int)$job['imjID'], 'revision' => $plan['sequence'], 'nodeID' => $nodeID,
            'imageID' => $imageID, 'source' => $plan['source'], 'target' => $plan['target'],
            'generation' => $work['generation'], 'step' => $work['step']] + $stores;
    }

    private static function _switchArchives(array $job, array $plan, array $rows): void
    {
        foreach ($rows as $row) {
            if ((int)$row['held']) {
                self::_archiveSave($job, self::STAGED, $plan, _('Waiting for a historical deployment or restore to finish.'));
                return;
            }
        }
        foreach ($rows as $id => $row) {
            $n = self::_query(
                "UPDATE imageArchive SET iaPathID = ? WHERE iaID = ? AND iaState = 'archived' AND iaPathID <=> ?",
                [$plan['to']['poolID'], $id, $row['iaPathID']]
            )->rowCount();
            if (1 !== $n) {
                throw self::_refusal(_('An archive binding changed during the move.'));
            }
        }
        $plan['retire'] = array_intersect_key($plan['copied'], $rows);
        $plan['switched'] = true;
        self::_archiveSave($job, self::SWITCHED, $plan);
    }

    /** Accept only an outcome for exactly the work the server assigned to this node. */
    public static function archiveReport(int $id, int $revision, string $outcome, array $nodeIDs, string $reason = ''): bool
    {
        self::_assertMain();
        $candidate = self::_job($id);
        if (null === $candidate || !in_array((int)$candidate['imjNodeID'], $nodeIDs, true)) {
            return false;
        }
        return self::$DB->retryTransaction(static function () use ($candidate, $id, $revision, $outcome, $nodeIDs, $reason): bool {
            $job = self::_lockedArchiveJob($id, (int)$candidate['imjImageID']);
            if (null === $job || !in_array((int)$job['imjNodeID'], $nodeIDs, true)) {
                return false;
            }
            $plan = self::_plan($job);
            if ($revision === ($plan['ack'] ?? null)) {
                return $outcome === ($plan['outcome'] ?? null);
            }
            $work = $plan['work'];
            if ($revision !== $plan['sequence'] || null === $work) {
                return false;
            }
            $step = $work['step'];
            if (!in_array($outcome, 'inspect' === $step ? ['new', 'present', 'failed'] : ['done', 'failed'], true)) {
                return false;
            }
            $row = $work['row'];
            if ('new' === $outcome || 'present' === $outcome) {
                $plan['prepared'][$row] = true;
                if ('new' === $outcome) {
                    $plan['new'][$row] = $work['generation'];
                }
            } elseif ('done' === $outcome) {
                if ('copy' === $step) {
                    $plan['copied'][$row] = $work['generation'];
                } elseif ('verify' === $step) {
                    $plan['proved'][$row] = true;
                } elseif ('retire' === $step) {
                    unset($plan['retire'][$row]);
                } else {
                    unset($plan['new'][$row]);
                }
            }
            $plan['work'] = null;
            $plan['ack'] = $revision;
            $plan['outcome'] = $outcome;
            $failed = 'failed' === $outcome;
            if ($failed && 'verify' === $step) {
                unset($plan['copied'][$row]);
                $plan['proved'] = [];
            }
            $plan['short'] = $failed ? _('The storage node could not verify or access an archive pool.') : '';
            self::_archiveSave($job, $failed ? self::FAILED : $job['imjState'], $plan,
                $failed ? ($reason ?: $plan['short']) : null);
            return true;
        });
    }

    private static function _archiveShown(array $job, array $plan): string
    {
        return md5(self::_encode([(int)$job['imjID'], !empty($plan['switched']), !empty($plan['canceled'])]));
    }

    private static function _archiveView(array $job, array $plan): array
    {
        $state = $job['imjState'];
        $silent = (int)($job['idle'] ?? 0) > 180;
        $message = (string)$job['imjReason'];
        if (self::FAILED === $state && '' !== $message && !StoragePaths::canReadPath((int)$job['imjNodeID'])) {
            $message = ($plan['short'] ?? '') ?: self::_noPoolText();
        }
        if ('' === $message) {
            $message = self::QUEUED === $state || $silent
                ? _('Waiting for the storage node to respond and support archived image moves.')
                : (!empty($plan['canceled']) ? _('Canceled. Waiting to remove unused copies from the destination.')
                    : (!empty($plan['switched']) ? _('Archive bindings have moved. FOG checks the destination before retiring the source.')
                        : _('FOG copies and verifies the archived generations.')));
        }
        return ['kind' => self::ARCHIVES, 'nodeID' => (int)$job['imjNodeID'],
            'from' => ['id' => $plan['source'], 'path' => $plan['from']['path']],
            'to' => ['id' => $plan['target'], 'path' => $plan['to']['path']],
            'state' => $state, 'message' => $message, 'needsHelp' => self::FAILED === $state,
            'folders' => [], 'snapins' => '', 'shown' => self::_archiveShown($job, $plan),
            'createdBy' => $job['imjUser'], 'created' => $job['imjCreated'], 'updated' => $job['imjUpdated'],
            'canRetry' => self::FAILED === $state, 'canCancel' => true];
    }
}
