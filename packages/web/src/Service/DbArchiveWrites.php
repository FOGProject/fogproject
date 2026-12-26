<?php
/**
 * The archive and restore writes, straight to the database.
 *
 * PHP version 7.4+
 *
 * @category DbArchiveWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Util\ImageGenerations;

/**
 * The main server's writes: the manager calls ImageVerify made before the
 * seam. The node report endpoint calls them too, after it checked a report.
 *
 * @category DbArchiveWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class DbArchiveWrites implements ArchiveWrites
{
    /**
     * {@inheritdoc}
     */
    public function archived($id, $bytes, $imageID, ?callable $onOk = null)
    {
        $archives = new ImageArchiveManager();
        $archives->markArchived($id, $bytes);
        // The image's own number, else the global setting (S5).
        $archives->trim($imageID, ImageGenerations::keepFor((int)$imageID));
        if (null !== $onOk) {
            $onOk();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function broken($id)
    {
        (new ImageArchiveManager())->markBroken($id);
    }

    /**
     * {@inheritdoc}
     */
    public function brokenArchived($imageID, $generation)
    {
        (new ImageArchiveManager())->markBrokenArchived($imageID, $generation);
    }

    /**
     * {@inheritdoc}
     */
    public function drop(array $row, ?callable $onOk = null)
    {
        (new ImageArchiveManager())->dropGeneration($row);
        if (null !== $onOk) {
            $onOk();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function stats(array $nodeIDs, array $stats)
    {
        (new ImageArchiveManager())->writeStats($nodeIDs, $stats);
    }

    /**
     * {@inheritdoc}
     */
    public function restoreMove($id, $from, $to, $message = '')
    {
        return (new ImageRestoreManager())->move($id, $from, $to, $message);
    }

    /**
     * {@inheritdoc}
     */
    public function deploymentPrepared(int $sourceID, int $nodeID, string $state, ?int $poolID = null): bool
    {
        return (new ImageArchiveManager())->deploymentPrepared($sourceID, $nodeID, $state, $poolID);
    }

    /**
     * {@inheritdoc}
     */
    public function restoreFail($id, $message)
    {
        (new ImageRestoreManager())->fail($id, $message);
    }

    /**
     * {@inheritdoc}
     */
    public function finishPlace($id, $newImageID, $generation, array $files, $checked)
    {
        (new ImageRestoreManager())->finishPlace($id, $newImageID, $generation, $files, $checked);
    }

    /**
     * {@inheritdoc}
     */
    public function failOrphans($message)
    {
        (new ImageRestoreManager())->failOrphans($message);
    }

    /**
     * {@inheritdoc}
     */
    public function manifests($nodeID)
    {
        return new ImageManifestFileManager();
    }

    /**
     * {@inheritdoc}
     */
    public function flush()
    {
    }
}
