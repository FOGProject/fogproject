<?php
/**
 * Resolves the archived source of an already authorized unicast deployment.
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\TaskType;
use FOG\Managers\ImageArchiveManager;

final class ArchiveUnicast extends FOGBase
{
    /**
     * Whether this task requires an archive source. Zero is a generation.
     *
     * @param object $task The task model.
     */
    public static function selected($task): bool
    {
        $generation = $task->get('archiveGeneration');
        return null !== $generation && '' !== $generation && false !== $generation;
    }

    /**
     * Resolve the source on the node pinned to the task, with no Current fallback.
     *
     * @param int $taskID Authorized task ID.
     * @param int $imageID The task's image.
     * @param int $nodeID The task's pinned storage node.
     * @param int $generation The task's pinned generation.
     * @param bool $checkLocalMount Verify the pool filesystem. Only for a
     *                              caller that runs on the serving node.
     * @return array The verified folder relative to the resolved root and its settings.
     */
    public static function ready(
        int $taskID,
        int $imageID,
        int $nodeID,
        int $generation,
        bool $checkLocalMount = false
    ): array {
        try {
            $image = new Image($imageID);
            $node = new StorageNode($nodeID);
            if ($imageID < 1 || $nodeID < 1 || $imageID !== (int)$image->get('id')
                || $nodeID !== (int)$node->get('id') || 1 !== (int)$node->get('isEnabled')
            ) {
                throw new DeployRefused(_('Archived deployment source is unavailable'));
            }
            $archives = new ImageArchiveManager();
            $source = $archives->readyDeployment('task', $taskID, $nodeID, null, $imageID, $checkLocalMount);
            $server = ImageArchiveStore::serverDir((string)self::getSetting('FOG_UUID'));
            if (null !== $source && $source['generation'] === $generation && '' !== $server
                && ImagingEngine::PARTCLONE === ($source['settings']['engine'] ?? $image->get('engine'))
            ) {
                return $source + [
                    'path' => ImageChunker::CHUNK_DIR . '/' . $server . '/' . ImageArchiveStore::DEPLOY_DIR . '/' . $source['id'],
                ];
            }
            if ($archives->deploymentPreparing($taskID, $imageID, $nodeID, $generation, null, 'task', $checkLocalMount)) {
                throw new ArchivePreparing(sprintf(_('Preparing archived generation %d'), $generation));
            }
        } catch (DeployRefused $error) {
            throw $error;
        } catch (\Exception $error) {
            throw new DeployRefused(_('Archived deployment source is unavailable'), 0, $error);
        }
        throw new DeployRefused(_('Archived deployment source is unavailable'));
    }

    /**
     * Resolve the archive pinned to this task and this particular handoff node.
     *
     * @param object $task The authorized task.
     * @param StorageNode|null $node The node selected at the handoff.
     * @param bool $admitting True when a new client is admitted. A pinned node an
     *                        admin set to no client slots then refuses it, but a
     *                        transfer already running keeps going (#3332).
     */
    public static function forTask($task, ?StorageNode $node, bool $admitting = false): array
    {
        $nodeID = (int)$task->get('storagenodeID');
        if (null === $node || $nodeID !== (int)$node->get('id')) {
            throw new DeployRefused(_('Archived deployment source is unavailable on this node'));
        }
        self::assertTaskType((int)$task->get('typeID'));
        if ($admitting && (int)$node->get('maxClients') < 1) {
            throw new DeployRefused(_('Archived deployment source has no client slots'));
        }
        return self::ready(
            (int)$task->get('id'),
            (int)$task->get('imageID'),
            $nodeID,
            (int)$task->get('archiveGeneration'),
            FosTlsPin::isLocalHost((string)$node->get('ip'))
        );
    }

    /**
     * The image metadata hostinfo exposes to post-download scripts.
     *
     * @param array $archive The verified archive returned by forTask().
     * @param int $defaultOS The OS used when no snapshot key exists.
     * @return array{imagepath:string, imageosid:int}
     */
    public static function scriptMetadata(array $archive, int $defaultOS): array
    {
        return [
            'imagepath' => $archive['path'],
            'imageosid' => array_key_exists('osID', $archive['settings'])
                ? (int)$archive['settings']['osID'] : $defaultOS,
        ];
    }

    /**
     * The archive selection is for native unicast deployment only.
     */
    public static function assertTaskType(int $typeID): void
    {
        $type = new TaskType($typeID);
        if (!$type->isValid() || !$type->isDeploy() || $type->isMulticast() || $type->isCapture()) {
            throw new DeployRefused(_('Archived deployment source is unavailable for this task'));
        }
    }

    /**
     * Keep an archived Partclone deployment on the native FOS runner.
     */
    public static function assertRunner(string $runner): void
    {
        if (ImagingEngine::RUNNER_FOS !== $runner) {
            throw new DeployRefused(_('An archived generation needs the native FOS deployment runner'));
        }
    }
}
