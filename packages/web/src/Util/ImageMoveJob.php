<?php
/**
 * Persistent moves of Current between pools on one native storage node.
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\FileDeleteQueue;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Managers\ImageVerificationManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Service\ImageVerify;
use FOG\Service\NodeWrites;

/** The main server owns placement, progress and the source deletion request. */
final class ImageMoveJob extends FOGBase
{
    const QUEUED = 'queued';
    const STAGED = 'staged';
    const SWITCHED = 'switched';
    const COMPLETE = 'complete';

    /** Start a move through the same scopes as choosing a pool for an image. */
    public static function request(int $imageID, int $nodeID, int $poolID): void
    {
        self::_assertMain();
        Authorization::assertPermission('image.edit');
        $image = new Image($imageID);
        $node = new StorageNode($nodeID);
        if (!$image->isValid() || !$node->isValid() || !Authorization::objectInScope('image', $imageID)
            || !Authorization::objectInScope('storagenode', $nodeID)
        ) {
            throw new \RuntimeException(_('The image or storage node was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        [$groups] = StoragePools::groupsAndMaster($imageID);
        StoragePools::assertGroupsSeen($groups);
        if (!in_array((int)$node->get('storagegroupID'), $groups, true)) {
            throw new \RuntimeException(_('The image does not use this storage node.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        Image::assertNotReserved((string)$image->get('path'));
        $place = StoragePaths::placement($image, $node);
        $path = ImageVerify::imageFolder($place['ftppath'], $image->get('path'));
        if (null === $path) {
            throw new \RuntimeException(_('The path of this image is not a folder inside the image store.'), HTTPResponseCodes::HTTP_CONFLICT);
        }
        WimImport::guard(static function () use ($image, $node, $imageID, $nodeID, $poolID, $place, $path): void {
            $release = StorageNode::lockImageFiles($imageID, (string)$node->get('ip'), $path, 0);
            if ($release === null) {
                throw new \RuntimeException(_('Another operation is using the image files. Try again.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            try {
                self::$DB->retryTransaction(static function () use ($image, $node, $imageID, $nodeID, $poolID, $place): void {
                    $previous = self::_query('SELECT imjState, imjQueueID FROM imageMoveJobs WHERE imjImageID = ? FOR UPDATE', [$imageID])
                        ->fetch(\PDO::FETCH_ASSOC);
                    if ($previous && ($previous['imjState'] !== self::COMPLETE || self::_deletePending((int)$previous['imjQueueID']))) {
                        throw new \RuntimeException(_('The previous move or its source cleanup is still pending.'), HTTPResponseCodes::HTTP_CONFLICT);
                    }
                    $plan = StoragePaths::pinCurrentMove($imageID, $nodeID, $poolID);
                    $plan['from'] = StoragePaths::currentMovePool($nodeID, $plan['source']);
                    $plan['to'] = StoragePaths::currentMovePool($nodeID, $poolID);
                    if ($plan['from']['ftppath'] !== rtrim($place['ftppath'], '/') || $plan['path'] !== $image->get('path')) {
                        throw new \RuntimeException(_('The image placement changed. Try again.'), HTTPResponseCodes::HTTP_CONFLICT);
                    }
                    $plan['address'] = (string)$node->get('ip');
                    $plan['port'] = (int)$node->sshPort();
                    $plan['token'] = bin2hex(random_bytes(16));
                    if ($previous) {
                        self::_query('DELETE FROM imageMoveJobs WHERE imjImageID = ?', [$imageID]);
                    }
                    self::_query(
                        'INSERT INTO imageMoveJobs (imjImageID, imjNodeID, imjPlan, imjCreated, imjUpdated) VALUES (?, ?, ?, NOW(), NOW())',
                        [$imageID, $nodeID, json_encode($plan, JSON_THROW_ON_ERROR)]
                    );
                    self::_audit(Audit::IMAGE_MOVE_REQUESTED, $imageID, $nodeID, $plan);
                });
            } finally {
                $release();
            }
        }, 'Current image move');
    }

    public static function view(int $imageID): ?array
    {
        $row = self::_query('SELECT imjState AS state, imjBusy AS busy, imjReason AS reason FROM imageMoveJobs WHERE imjImageID = ?', [$imageID])
            ->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function status(int $imageID): array
    {
        self::_assertMain();
        $job = self::view($imageID);
        $state = $job['state'] ?? '';
        $texts = [
            '' => _('Choose a pool to move the current copy.'),
            self::QUEUED => _('Waiting or copying the current image.'),
            self::STAGED => _('The copy is verified and waiting for the placement switch.'),
            self::SWITCHED => _('The placement has switched and is being checked.'),
            self::COMPLETE => _('The move completed. The old copy is queued for safe removal.'),
        ];
        $busy = $state !== '' && $state !== self::COMPLETE;
        if ($state === self::COMPLETE) {
            $queueID = self::_query('SELECT imjQueueID FROM imageMoveJobs WHERE imjImageID = ?', [$imageID])->fetchColumn();
            $busy = self::_deletePending((int)$queueID);
            if (!$busy) {
                $texts[self::COMPLETE] = _('The move completed.');
            }
        }
        return ['text' => $texts[$state] ?? _('Unknown move state.'), 'active' => $busy,
            'reason' => !empty($job['reason']) ? sprintf(_('The worker will try again. Last error: %s'), $job['reason']) : ''];
    }

    /** A pool must remain available until the copy has been checked at its new placement. */
    public static function assertPoolNotMoving(int $nodeID, int $poolID): void
    {
        $rows = self::_query('SELECT imjPlan FROM imageMoveJobs WHERE imjNodeID = ? AND imjState <> ?',
            [$nodeID, self::COMPLETE])->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($rows as $stored) {
            $plan = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
            if (in_array($poolID, [$plan['source'], $plan['target']], true)) {
                throw new \RuntimeException(_('An image move uses this storage pool.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
        }
    }

    /** One step per job, from the existing FileDeleter service on the main server. */
    public static function runAll(): void
    {
        if (NodeWrites::active()) {
            return;
        }
        $ids = self::_query('SELECT imjID FROM imageMoveJobs WHERE imjState <> ? ORDER BY imjID', [self::COMPLETE])
            ->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            try {
                self::_pass((int)$id);
            } catch (\Throwable $error) {
                self::logFault('Current image move: ' . $error->getMessage());
            }
        }
    }

    private static function _pass(int $id): void
    {
        $job = self::_job($id);
        if (!$job) {
            return;
        }
        $plan = json_decode($job['imjPlan'], true, 512, JSON_THROW_ON_ERROR);
        $imageID = (int)$job['imjImageID'];
        $nodeID = (int)$job['imjNodeID'];
        $root = self::SWITCHED === $job['imjState'] ? $plan['to']['ftppath'] : $plan['from']['ftppath'];
        $path = ImageVerify::imageFolder($root, $plan['path']);
        $release = StorageNode::lockImageFiles($imageID, $plan['address'], $path ?? $root, 0);
        if ($release === null) {
            return;
        }
        $connection = self::$DB->link();
        $connectionID = self::_connectionID($connection);
        $alive = static function () use ($connection, $connectionID): void {
            if (self::$DB->link() !== $connection || self::_connectionID($connection) !== $connectionID) {
                throw new \RuntimeException(_('The move lost its database connection.'));
            }
        };
        try {
            $job = self::_job($id);
            if (!$job || ($job['imjState'] === self::QUEUED && (int)$job['age'] < ImageEngineJob::SETTLE_SECONDS)
                || ($job['imjBusy'] !== null && (int)$job['busyAge'] < ImageEngineJob::SETTLE_SECONDS)
            ) {
                return;
            }
            $alive();
            self::_query('UPDATE imageMoveJobs SET imjBusy = NOW(), imjUpdated = NOW(), imjReason = NULL WHERE imjID = ?', [$id]);
            self::_step($job, $plan, $imageID, $nodeID, $alive);
        } catch (\Throwable $error) {
            $alive();
            self::_query('UPDATE imageMoveJobs SET imjBusy = NULL, imjReason = ?, imjUpdated = NOW() WHERE imjID = ?',
                [$error instanceof \PDOException ? _('The database could not record the move.') : mb_substr($error->getMessage(), 0, 1000), $id]);
            throw $error;
        } finally {
            $release();
        }
    }

    private static function _step(array $job, array $plan, int $imageID, int $nodeID, callable $alive): void
    {
        $id = (int)$job['imjID'];
        $node = new StorageNode($nodeID);
        if (!$node->isValid() || $node->get('ip') !== $plan['address'] || (int)$node->sshPort() !== $plan['port']
            || StoragePaths::currentMovePool($nodeID, $plan['source']) !== $plan['from']
            || StoragePaths::currentMovePool($nodeID, $plan['target']) !== $plan['to']
        ) {
            throw new \RuntimeException(_('A storage node or pool changed during the move.'));
        }
        $current = self::_query('SELECT ionPathID FROM imageOnNode WHERE ionImageID = ? AND ionNodeID = ? AND ionMoving = 1',
            [$imageID, $nodeID])->fetchColumn();
        $expected = $job['imjState'] === self::SWITCHED ? $plan['target'] : $plan['source'];
        if ((int)$current !== $expected) {
            throw new \RuntimeException(_('The image placement changed. Try again.'));
        }
        $ssh = clone self::$FOGSSH;
        if (!$node->sftpConnect($ssh)) {
            throw new \RuntimeException(_('The storage node could not be reached for the move.'));
        }
        try {
            $files = new ImageMoveFiles($ssh, $alive);
            $from = $files->poolFacts($plan['from']);
            $to = $files->poolFacts($plan['to']);
            if ($from['identity'] === $to['identity'] || (isset($plan['identities']) && $plan['identities'] !== [$from['identity'], $to['identity']])) {
                throw new \RuntimeException(_('The move pools resolve to the same folder or changed during the move.'));
            }
            if (!isset($plan['identities'])) {
                $plan['identities'] = [$from['identity'], $to['identity']];
                self::_query('UPDATE imageMoveJobs SET imjPlan = ? WHERE imjID = ?', [json_encode($plan, JSON_THROW_ON_ERROR), $id]);
            }
            $stage = $plan['to']['ftppath'] . '/dev/.fog-move-' . $plan['token'] . '/current';
            $dst = $files->folder($plan['to']['ftppath'], $plan['path'], $job['imjState'] === self::STAGED);
            $ssh->assertCurrentMoveMounts($plan['to']['path'], $plan['to']['path'] . '/' . trim($plan['path'], '/'));
            $ssh->assertCurrentMoveMounts($plan['to']['path'], $plan['to']['path'] . '/dev/.fog-move-' . $plan['token']);
            $ssh->assertCurrentMoveMounts($plan['from']['path'], $plan['from']['path'] . '/' . trim($plan['path'], '/'));
            if ($job['imjState'] === self::QUEUED) {
                $src = $files->folder($plan['from']['ftppath'], $plan['path']);
                $manifest = $files->manifest($src);
                $available = $to['free'] - StoragePaths::currentMoveMinimum($nodeID, $plan['target']);
                $files->stage($src, $dst, $stage, $manifest, $available);
                $ssh->syncCurrentMove($plan['to']['path']);
                $alive();
                $plan['files'] = $manifest;
                self::_query('UPDATE imageMoveJobs SET imjPlan = ?, imjManifest = ?, imjState = ?, imjBusy = NULL, imjUpdated = NOW() WHERE imjID = ?',
                    [json_encode($plan, JSON_THROW_ON_ERROR), ImageMoveFiles::digest($manifest), self::STAGED, $id]);
            } elseif ($job['imjState'] === self::STAGED) {
                $files->verify($files->folder($plan['from']['ftppath'], $plan['path']), $job['imjManifest']);
                $files->publish($stage, $dst, $job['imjManifest']);
                $ssh->syncCurrentMove($plan['to']['path']);
                $alive();
                self::$DB->retryTransaction(static function () use ($id, $imageID, $nodeID, $plan): void {
                    self::_assertPools($nodeID, $plan);
                    StoragePaths::switchCurrentMove($imageID, $nodeID, $plan);
                    (new ImageVerificationManager())->markRepairing($imageID, $nodeID, $plan['generation'], false);
                    self::_query('UPDATE imageMoveJobs SET imjState = ?, imjBusy = NULL, imjUpdated = NOW() WHERE imjID = ?',
                        [self::SWITCHED, $id]);
                });
            } elseif ($job['imjState'] === self::SWITCHED) {
                $files->verify($dst, $job['imjManifest']);
                $alive();
                self::$DB->retryTransaction(static function () use ($id, $imageID, $nodeID, $node, $plan): void {
                    self::_assertPools($nodeID, $plan);
                    StoragePaths::finishCurrentMove($imageID, $nodeID, $plan['target']);
                    $queue = FileDeleteQueue::queueCurrentMove($plan['path'], (int)$node->get('storagegroupID'), $nodeID, $plan['from']);
                    self::_audit(Audit::IMAGE_MOVE_COMPLETED, $imageID, $nodeID, $plan);
                    self::_query('UPDATE imageMoveJobs SET imjState = ?, imjQueueID = ?, imjBusy = NULL, imjUpdated = NOW() WHERE imjID = ?',
                        [self::COMPLETE, $queue, $id]);
                });
            } else {
                throw new \RuntimeException(_('The move has an unknown state.'));
            }
        } finally {
            $ssh->disconnect();
        }
    }

    private static function _assertPools(int $nodeID, array $plan): void
    {
        if (StoragePaths::currentMovePool($nodeID, $plan['source'], true) !== $plan['from']
            || StoragePaths::currentMovePool($nodeID, $plan['target'], true) !== $plan['to']
        ) {
            throw new \RuntimeException(_('A storage pool changed during the move.'));
        }
    }

    public static function cleanupPlacement(int $queueID): ?array
    {
        $job = self::_query('SELECT imjImageID, imjNodeID, imjPlan, imjManifest FROM imageMoveJobs WHERE imjQueueID = ? AND imjState = ?',
            [$queueID, self::COMPLETE])->fetch(\PDO::FETCH_ASSOC);
        if (!$job) {
            return null;
        }
        $plan = json_decode($job['imjPlan'], true, 512, JSON_THROW_ON_ERROR);
        return [
            'imageID' => (int)$job['imjImageID'], 'nodeID' => (int)$job['imjNodeID'], 'poolID' => (int)$plan['target'],
            'path' => $plan['path'], 'source' => $plan['from'], 'sourceIdentity' => $plan['identities'][0],
            'destination' => $plan['to'], 'destinationIdentity' => $plan['identities'][1], 'manifest' => $plan['files'],
        ];
    }

    private static function _deletePending(int $id): bool
    {
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        return (bool)self::_query('SELECT 1 FROM fileDeleteQueue WHERE fdqID = ? AND fdqState IN ('
            . implode(',', array_fill(0, count($states), '?')) . ')', array_merge([$id], $states))->fetchColumn();
    }

    private static function _job(int $id): ?array
    {
        $row = self::_query('SELECT *, TIMESTAMPDIFF(SECOND, imjCreated, NOW()) AS age, '
            . 'TIMESTAMPDIFF(SECOND, imjBusy, NOW()) AS busyAge FROM imageMoveJobs WHERE imjID = ? AND imjState <> ?',
            [$id, self::COMPLETE])->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function _audit(string $type, int $imageID, int $nodeID, array $plan): void
    {
        $row = [
            'type' => $type, 'subjectType' => 'image', 'subjectID' => $imageID,
            'subjectLabel' => (string)(new Image($imageID))->get('name'),
            'permission' => 'image.edit', 'outcome' => Audit::ALLOWED, 'renderable' => 1,
            'text' => sprintf('Node %d, pool %d to %d', $nodeID, $plan['source'], $plan['target']),
        ];
        if ($type === Audit::IMAGE_MOVE_COMPLETED) {
            $row['createdBy'] = Audit::MACHINE_ACTOR;
            $row['authSource'] = Audit::SOURCE_FILE_DELETER;
        }
        if (!Audit::record($row)) {
            throw new \RuntimeException(_('The move audit entry could not be stored.'));
        }
    }

    private static function _connectionID(\PDO $connection): string
    {
        $query = $connection->query('SELECT CONNECTION_ID()');
        $id = (string)$query->fetchColumn();
        $query->closeCursor();
        return $id;
    }

    private static function _query(string $sql, array $args): \PDOStatement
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
}
