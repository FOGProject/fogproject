<?php
/**
 * Image manifest file manager class
 *
 * PHP version 7.4+
 *
 * @category ImageManifestFileManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Image manifest file manager class
 *
 * Reads and writes the manifest of one generation of an image (schema step
 * 518, #2429). ImageVerify records it. TaskQueue::_moveUpload() drops the
 * older generations when a capture lands.
 *
 * @category ImageManifestFileManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageManifestFileManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'imageManifestFiles';
    /**
     * The manifest of one generation of an image.
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return array relative path => ['size' => int, 'sha256' => string]
     */
    public function forGeneration($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `imfPath`,`imfSize`,`imfSha256` FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` = ? AND `imfGeneration` = ?'
        );
        $st->execute([(int)$imageID, (int)$generation]);
        $files = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $files[(string)$row['imfPath']] = [
                'size' => (int)$row['imfSize'],
                'sha256' => (string)$row['imfSha256'],
            ];
        }
        return $files;
    }
    /**
     * Does a manifest exist for this generation?
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return bool
     */
    public function hasGeneration($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` = ? AND `imfGeneration` = ? LIMIT 1'
        );
        $st->execute([(int)$imageID, (int)$generation]);
        return false !== $st->fetchColumn();
    }
    /**
     * The total size of a generation's manifest files (#2331, S6).
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return int|null The bytes; null when the generation has no manifest
     */
    public function generationSize($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT COUNT(*) AS `n`, SUM(`imfSize`) AS `bytes` FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` = ? AND `imfGeneration` = ?'
        );
        $st->execute([(int)$imageID, (int)$generation]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row) || (int)$row['n'] < 1) {
            return null;
        }
        return (int)$row['bytes'];
    }
    /**
     * generationSize() of every generation of some images, in one query.
     *
     * @param int[] $imageIDs The images.
     *
     * @return array image id => [generation => bytes]; a generation with no
     *               manifest is left out
     */
    public function generationSizes(array $imageIDs)
    {
        $imageIDs = array_values(array_unique(array_map('intval', $imageIDs)));
        if (count($imageIDs) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT `imfImageID`, `imfGeneration`, SUM(`imfSize`) AS `bytes` FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` IN (' . implode(',', array_fill(0, count($imageIDs), '?')) . ')'
            . ' GROUP BY `imfImageID`, `imfGeneration`'
        );
        $st->execute($imageIDs);
        $sizes = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sizes[(int)$row['imfImageID']][(int)$row['imfGeneration']] = (int)$row['bytes'];
        }
        return $sizes;
    }
    /**
     * Records the manifest of one generation, in place of any earlier try.
     *
     * @param int    $imageID    The image.
     * @param int    $generation The generation.
     * @param array  $files      relative path => ['size', 'sha256']
     * @param string $now        The storage-zone datetime; only a test passes it
     * @param bool   $inOuter    True when the caller already holds a
     *                           transaction (PDODB::transaction()): the
     *                           rows are written in it, with no begin, commit
     *                           or rollback of their own
     *
     * @return void
     */
    public function replace($imageID, $generation, array $files, $now = null, $inOuter = false)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        if (!$inOuter) {
            $db->beginTransaction();
        }
        try {
            $db->prepare(
                'DELETE FROM `imageManifestFiles`'
                . ' WHERE `imfImageID` = ? AND `imfGeneration` = ?'
            )->execute([(int)$imageID, (int)$generation]);
            $ins = $db->prepare(
                'INSERT INTO `imageManifestFiles` (`imfImageID`,'
                . '`imfGeneration`,`imfPath`,`imfSize`,`imfSha256`,'
                . '`imfCreatedAt`) VALUES (?,?,?,?,?,?)'
            );
            foreach ($files as $path => $info) {
                $ins->execute(
                    [
                        (int)$imageID,
                        (int)$generation,
                        (string)$path,
                        (int)$info['size'],
                        (string)$info['sha256'],
                        $now,
                    ]
                );
            }
            if (!$inOuter) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if (!$inOuter) {
                $db->rollBack();
            }
            throw $e;
        }
    }
    /**
     * Drops the manifests of the generations before this one.
     *
     * A generation that has an imageArchive row for the same image keeps its
     * manifest (#2331): the archive restores the generation and checks each
     * rebuilt file against these rows.
     *
     * @param int $imageID    The image.
     * @param int $generation The generation to keep, and everything after it.
     *
     * @return void
     */
    public function purgeOlder($imageID, $generation)
    {
        self::$DB->link()->prepare(
            'DELETE FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` = ? AND `imfGeneration` < ?'
            . ' AND `imfGeneration` NOT IN ('
            . 'SELECT `iaGeneration` FROM `imageArchive` WHERE `iaImageID` = ?)'
        )->execute([(int)$imageID, (int)$generation, (int)$imageID]);
    }
}
