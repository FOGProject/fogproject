<?php
/**
 * Image restore manager class
 *
 * PHP version 7.4+
 *
 * @category ImageRestoreManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\Image;
use FOG\Util\StoragePaths;
use FOG\Webhook\EntityEvents;

/**
 * Image restore manager class
 *
 * The collection side of the restore requests (schema step 564, #2331).
 *
 * @category ImageRestoreManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageRestoreManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'imageRestore';
    /**
     * The states of a restore that is not over: it holds its generation
     * (retention and delete skip it) and its temp folder.
     *
     * @var string[]
     */
    const OPEN_STATES = ['queued', 'running', 'placing'];
    /**
     * The exception code for "the pool is unavailable": the restore waits.
     *
     * @var int
     */
    const E_POOL_WAITS = 5002;
    /**
     * OPEN_STATES as the inside of a SQL IN (...) list: 'queued', ...
     * The values are constants of this class, never input.
     *
     * @return string
     */
    public static function openStatesSql()
    {
        return "'" . implode("', '", self::OPEN_STATES) . "'";
    }
    /**
     * The restores in some states whose archive is on some nodes, oldest
     * first (the rebuild, S3).
     *
     * @param int[]    $nodeIDs The nodes that hold the archive.
     * @param string[] $states  The states.
     * @param int[]    $storeIDs The store keys for this pass (0 is legacy).
     *
     * @return array each ['id', 'sourceImageID', 'generation', 'newImageID',
     *               'state', 'nodeID', 'poolID' (null is legacy), 'poolPath',
     *               'poolEnabled'], ints but the state, the path and the flag
     */
    public function rowsForNodes(array $nodeIDs, array $states, array $storeIDs = [])
    {
        $nodeIDs = array_values(array_map('intval', $nodeIDs));
        $states = array_values(array_map('strval', $states));
        if (count($nodeIDs) < 1 || count($states) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT r.`irID`, r.`irSourceImageID`, r.`irGeneration`,'
            . ' r.`irNewImageID`, r.`irState`, a.`iaNodeID`, a.`iaPathID`, p.`snpPath`, p.`snpEnabled`'
            . ' FROM `imageRestore` r'
            . ' JOIN `imageArchive` a ON a.`iaImageID` = r.`irSourceImageID`'
            . ' AND a.`iaGeneration` = r.`irGeneration`'
            . ' LEFT JOIN `storageNodePaths` p ON p.`snpID` = a.`iaPathID`'
            . ' WHERE a.`iaNodeID` IN (' . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
            . ' AND r.`irState` IN (' . implode(',', array_fill(0, count($states), '?')) . ')'
            . ($storeIDs ? ' AND COALESCE(a.`iaPathID`, 0) IN ('
                . implode(',', array_fill(0, count($storeIDs), '?')) . ')' : '')
            . ' ORDER BY r.`irID`'
        );
        $st->execute(array_merge($nodeIDs, $states, array_values($storeIDs)));
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['irID'],
                'sourceImageID' => (int)$row['irSourceImageID'],
                'generation' => (int)$row['irGeneration'],
                'newImageID' => (int)$row['irNewImageID'],
                'state' => (string)$row['irState'],
                'nodeID' => (int)$row['iaNodeID'],
                'poolID' => null === $row['iaPathID'] ? null : (int)$row['iaPathID'],
                'poolPath' => (string)$row['snpPath'],
                'poolEnabled' => (bool)$row['snpEnabled'],
            ];
        }
        return $rows;
    }
    /**
     * Moves a restore from one state to another, with a message, only while
     * it is in the first. The move from `running` to `placing` also records
     * where the new image is, in the same transaction and before any file is
     * placed: a delete of that image then finds the right folder.
     *
     * @param int    $id      The restore.
     * @param string $from    The state it must be in.
     * @param string $to      The state to set.
     * @param string $message The message; cut to 255 characters.
     *
     * @return bool true when the row moved
     *
     * @throws \RuntimeException when the new image has another placement
     */
    public function move($id, $from, $to, $message = '', ?int $nodeID = null, ?int $poolID = null)
    {
        $db = self::$DB->link();
        $st = $db->prepare(
            'UPDATE `imageRestore` SET `irState` = ?, `irMessage` = ?'
            . ' WHERE `irID` = ? AND `irState` = ?'
            . self::restoreStoreWhere()
        );
        $values = [
            (string)$to, mb_substr((string)$message, 0, 255), (int)$id, (string)$from, $nodeID, $nodeID, $poolID, $poolID
        ];
        if ('running' !== $from || 'placing' !== $to) {
            $st->execute($values);
            return $st->rowCount() > 0;
        }
        $find = $db->prepare(
            'SELECT r.`irNewImageID`, a.`iaNodeID` FROM `imageRestore` r'
            . ' JOIN `imageArchive` a ON a.`iaImageID` = r.`irSourceImageID`'
            . ' AND a.`iaGeneration` = r.`irGeneration` WHERE r.`irID` = ?'
        );
        $find->execute([(int)$id]);
        $row = $find->fetch(\PDO::FETCH_NUM);
        $find->closeCursor();
        if (false === $row) {
            return false;
        }
        $db->beginTransaction();
        try {
            // The image is locked first, as in finishPlace().
            $moved = '' === Image::changingRefusal((int)$row[0], ' FOR UPDATE')
                && $st->execute($values) && $st->rowCount() > 0;
            if ($moved) {
                self::_bindPlacement((int)$row[0], (int)$row[1], $poolID);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $moved;
    }
    /**
     * Records the pool of a restored image on the node that places it. A
     * placement that is there is never changed.
     *
     * With no pool the files go to the node's own folder. That needs a record
     * only when an image without one belongs to another folder of the node.
     *
     * @param int      $imageID The new image.
     * @param int      $nodeID  The node.
     * @param int|null $poolID  The pool of the archive, or legacy.
     *
     * @return void
     *
     * @throws \RuntimeException when the image has another placement, or needs
     *                           a pool record that is not there
     */
    private static function _bindPlacement(int $imageID, int $nodeID, ?int $poolID): void
    {
        $db = self::$DB->link();
        $bind = true;
        if (null === $poolID) {
            [$poolID, $bind] = StoragePaths::ownFolderPool($nodeID);
        }
        if ($bind && null !== $poolID) {
            $db->prepare(
                'INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE `ionPathID` = `ionPathID`'
            )->execute([$imageID, $nodeID, $poolID]);
        }
        $placement = $db->prepare(
            'SELECT `ionPathID`, `ionMoving` FROM `imageOnNode` WHERE `ionImageID` = ? AND `ionNodeID` = ? FOR UPDATE'
        );
        $placement->execute([$imageID, $nodeID]);
        $placed = $placement->fetch(\PDO::FETCH_NUM);
        $placement->closeCursor();
        if (false !== $placed && ($poolID !== (int)$placed[0] || (int)$placed[1])) {
            throw new \RuntimeException(_('The restored image has a different storage placement'));
        }
        // With no record the image would be looked for in the default pool.
        if ($bind && null === $poolID) {
            throw new \RuntimeException(
                _('No storage pool has the path and the FTP path of this storage node, so deploys would look for the image in the default pool. Add the folder of the node as a storage pool, then start the restore again.')
            );
        }
    }
    /**
     * Fails a restore from any state but `done` and `failed`.
     *
     * @param int    $id      The restore.
     * @param string $message The message; cut to 255 characters.
     *
     * @return void
     */
    public function fail($id, $message, ?int $nodeID = null, ?int $poolID = null)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageRestore` SET `irState` = 'failed', `irMessage` = ?"
            . ' WHERE `irID` = ? AND `irState` IN (' . self::openStatesSql() . ')'
            . self::restoreStoreWhere()
        )->execute([mb_substr((string)$message, 0, 255), (int)$id, $nodeID, $nodeID, $poolID, $poolID]);
    }

    /**
     * Compare the recorded archive store as part of the restore update.
     *
     * @return string
     */
    private static function restoreStoreWhere(): string
    {
        return ' AND EXISTS (SELECT 1 FROM `imageArchive` a WHERE a.`iaImageID` = `irSourceImageID`'
            . ' AND a.`iaGeneration` = `irGeneration` AND (? IS NULL OR a.`iaNodeID` = ?)'
            . ' AND (a.`iaPathID` = ? OR (a.`iaPathID` IS NULL AND ? IS NULL))'
            . ' AND (a.`iaPathID` IS NULL OR EXISTS (SELECT 1 FROM `storageNodePaths` p'
            . ' WHERE p.`snpID` = a.`iaPathID` AND p.`snpNodeID` = a.`iaNodeID` AND p.`snpEnabled` = 1)))';
    }
    /**
     * Fails every open restore whose generation has no archive row any more:
     * no node can rebuild it.
     *
     * @param string $message The message.
     *
     * @return void
     */
    public function failOrphans($message)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageRestore` SET `irState` = 'failed', `irMessage` = ?"
            . ' WHERE `irState` IN (' . self::openStatesSql() . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM `imageArchive`'
            . ' WHERE `iaImageID` = `irSourceImageID` AND `iaGeneration` = `irGeneration`)'
        )->execute([mb_substr((string)$message, 0, 255)]);
    }
    /**
     * The ids of the restores whose temp folder or result file the sweep
     * must keep: `running` and `placing`.
     *
     * @return int[]
     */
    public function activeIDs()
    {
        $st = self::$DB->link()->query(
            "SELECT `irID` FROM `imageRestore` WHERE `irState` IN ('running', 'placing')"
        );
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }
    /**
     * The end of the Place, in one transaction: the new image's manifest
     * rows, the image enabled, and the restore `done` with what it was
     * checked against. Any error rolls back all of it and throws; the caller
     * then fails the restore, and the image stays disabled.
     *
     * An archived import whose file changed, or whose settings are lost
     * (#3619), gives the files back with no manifest: no deploy can use them
     * until a new import, and the restore says so.
     *
     * @param int    $id         The restore, `placing`.
     * @param int    $newImageID The new image.
     * @param int    $generation The new image's own generation.
     * @param array  $files      path => ['size', 'sha256'], as read.
     * @param string $checked    `manifest` or `ingest`.
     * @param int|null $nodeID  The node that placed the files.
     * @param int|null $poolID  The pool that received the files, or legacy.
     *
     * @return void
     *
     * @throws \Throwable
     */
    public function finishPlace(
        $id,
        $newImageID,
        $generation,
        array $files,
        $checked,
        ?int $nodeID = null,
        ?int $poolID = null
    )
    {
        $db = self::$DB->link();
        $sourceID = null;
        if (null !== $poolID) {
            // Read before the transaction: a plain read in it would open the
            // snapshot before the locks. The ID is compared again below.
            $identity = $db->prepare('SELECT `irSourceImageID` FROM `imageRestore` WHERE `irID` = ?');
            $identity->execute([(int)$id]);
            $sourceID = (int)$identity->fetchColumn();
            $identity->closeCursor();
        }
        $db->beginTransaction();
        try {
            if (null !== $sourceID) {
                $imageIDs = [$sourceID, (int)$newImageID];
                sort($imageIDs, SORT_NUMERIC);
                foreach ($imageIDs as $imageID) {
                    $refusal = Image::changingRefusal($imageID, ' FOR UPDATE');
                    if ('' !== $refusal) {
                        throw new \RuntimeException($refusal);
                    }
                }
            }
            $source = $db->prepare(
                'SELECT r.`irSourceImageID`, r.`irGeneration`, a.`iaNodeID`, a.`iaPathID`'
                . ' FROM `imageRestore` r JOIN `imageArchive` a ON a.`iaImageID` = r.`irSourceImageID`'
                . ' AND a.`iaGeneration` = r.`irGeneration`'
                . " WHERE r.`irID` = ? AND r.`irNewImageID` = ? AND r.`irState` = 'placing' FOR UPDATE"
            );
            $source->execute([(int)$id, (int)$newImageID]);
            $from = $source->fetch(\PDO::FETCH_ASSOC);
            $source->closeCursor();
            if (false === $from || (null !== $sourceID && $sourceID !== (int)$from['irSourceImageID'])
                || (null !== $nodeID && $nodeID !== (int)$from['iaNodeID'])
                || $poolID !== (null === $from['iaPathID'] ? null : (int)$from['iaPathID'])
            ) {
                throw new \RuntimeException(_('The restore placement changed'));
            }
            if (null !== $poolID) {
                $pool = $db->prepare(
                    'SELECT `snpID` FROM `storageNodePaths` WHERE `snpNodeID` = ? AND `snpID` = ?'
                    . ' AND `snpEnabled` = 1 FOR UPDATE'
                );
                $pool->execute([$nodeID, $poolID]);
                $available = false !== $pool->fetchColumn();
                $pool->closeCursor();
                if (!$available || null === $nodeID) {
                    throw new \RuntimeException(_('The restore storage pool is unavailable'), self::E_POOL_WAITS);
                }
                try {
                    StoragePaths::archiveStore($nodeID, $poolID);
                } catch (\PDOException $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    throw new \RuntimeException($e->getMessage(), self::E_POOL_WAITS, $e);
                }
                self::_bindPlacement((int)$newImageID, $nodeID, $poolID);
            }
            $why = (new ImageArchiveManager())->whyNotDeployable(
                (int)$from['irSourceImageID'],
                (int)$from['irGeneration'],
                $files,
                'manifest' === $checked
            );
            // Inside this transaction: the rows commit with the enable and
            // the `done`, or roll back with them.
            if ('' === $why) {
                (new ImageManifestFileManager())->replace($newImageID, $generation, $files, null, true);
            }
            $db->prepare('UPDATE `images` SET `imageEnabled` = 1 WHERE `imageID` = ?')
                ->execute([(int)$newImageID]);
            $st = $db->prepare(
                "UPDATE `imageRestore` SET `irState` = 'done', `irChecked` = ?, `irMessage` = ?"
                . " WHERE `irID` = ? AND `irState` = 'placing'"
            );
            $st->execute([(string)$checked, mb_substr($why, 0, 255),(int)$id]);
            if (1 !== $st->rowCount()) {
                throw new \RuntimeException(_('The restore is no longer placing'));
            }
            $db->commit();
            // #3216: the raw UPDATE skips Image::save(). After the commit,
            // so a rolled-back restore announces nothing.
            EntityEvents::updatedMany('image', [(int)$newImageID], ['isEnabled']);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
    /**
     * Every restore request that came from one image, oldest first.
     *
     * @param int $imageID The source image.
     *
     * @return array each ['id', 'generation', 'imageID' (the new image),
     *               'state', 'checked', 'message', 'created']
     */
    public function forImage($imageID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `irID`, `irGeneration`, `irNewImageID`, `irState`,'
            . ' `irChecked`, `irMessage`, `irCreated` FROM `imageRestore`'
            . ' WHERE `irSourceImageID` = ? ORDER BY `irID`'
        );
        $st->execute([(int)$imageID]);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['irID'],
                'generation' => (int)$row['irGeneration'],
                'imageID' => (int)$row['irNewImageID'],
                'state' => (string)$row['irState'],
                'checked' => (string)$row['irChecked'],
                'message' => (string)$row['irMessage'],
                'created' => (string)$row['irCreated']
            ];
        }
        return $rows;
    }
}
