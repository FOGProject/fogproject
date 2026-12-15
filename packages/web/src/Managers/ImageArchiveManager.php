<?php
/**
 * Image archive manager class
 *
 * PHP version 7.4+
 *
 * @category ImageArchiveManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Image archive manager class
 *
 * The collection side of the archive tier (schema step 558, #2331).
 *
 * @category ImageArchiveManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageArchiveManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'imageArchive';
    /**
     * The rows of some nodes in one state, oldest generation first (S2).
     *
     * @param int[]  $nodeIDs The nodes.
     * @param string $state   The state.
     *
     * @return array each ['id', 'imageID', 'generation', 'pendingPath'], ints
     *               but the path; by generation, then id
     */
    public function rowsInState(array $nodeIDs, $state)
    {
        $nodeIDs = array_values(array_map('intval', $nodeIDs));
        if (count($nodeIDs) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT `iaID`, `iaImageID`, `iaGeneration`, `iaPendingPath`'
            . ' FROM `imageArchive` WHERE `iaState` = ? AND `iaNodeID` IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
            . ' ORDER BY `iaGeneration`, `iaID`'
        );
        $st->execute(array_merge([(string)$state], $nodeIDs));
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['iaID'],
                'imageID' => (int)$row['iaImageID'],
                'generation' => (int)$row['iaGeneration'],
                'pendingPath' => (string)$row['iaPendingPath']
            ];
        }
        return $rows;
    }
    /**
     * Whether any image has its own archive keep number above 0 (#2857).
     * The node service reads it with IMAGEARCHIVEGENERATIONS to know that
     * the archive is on, so it claims no folder on an install that never
     * turned the archive on.
     *
     * @return bool
     */
    public function anyImageKeeps()
    {
        $st = self::$DB->link()->query(
            'SELECT 1 FROM `images` WHERE `imageArchiveKeep` > 0 LIMIT 1'
        );
        return false !== $st && false !== $st->fetchColumn();
    }
    /**
     * Every node row whose ftppath is this one, enabled or not, on any
     * machine. The sweep keeps their archives: keeping too much only leaves
     * an orphan, but keeping too little deletes an archive.
     *
     * @param string $ftppath The ftppath.
     *
     * @return int[] the node ids
     */
    public function nodeIDsWithPath($ftppath)
    {
        $want = rtrim((string)$ftppath, '/');
        $ids = [];
        $st = self::$DB->link()->query(
            'SELECT `ngmID`, `ngmFTPPath` FROM `nfsGroupMembers`'
        );
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (rtrim((string)$row['ngmFTPPath'], '/') === $want) {
                $ids[] = (int)$row['ngmID'];
            }
        }
        return $ids;
    }
    /**
     * The generations whose recipe folders the sweep keeps: every row of
     * the nodes, in any state but `deleting`.
     *
     * @param int[] $nodeIDs The nodes that share one ftppath.
     *
     * @return string[] "<imageID>/<generation>", sorted
     */
    public function keepList(array $nodeIDs)
    {
        $nodeIDs = array_values(array_map('intval', $nodeIDs));
        if (count($nodeIDs) < 1) {
            return [];
        }
        // A `deleting` generation with a restore queued, running or placing
        // is kept too, until the restore ends (S3).
        $st = self::$DB->link()->prepare(
            "SELECT `iaImageID`, `iaGeneration` FROM `imageArchive`"
            . " WHERE (`iaState` <> 'deleting' OR EXISTS (SELECT 1 FROM `imageRestore`"
            . ' WHERE `irSourceImageID` = `iaImageID` AND `irGeneration` = `iaGeneration`'
            . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . ')))'
            . ' AND `iaNodeID` IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
        );
        $st->execute($nodeIDs);
        $keep = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $keep[] = (int)$row['iaImageID'] . '/' . (int)$row['iaGeneration'];
        }
        sort($keep, SORT_STRING);
        return $keep;
    }
    /**
     * Marks a pending row archived, with the bytes it added to the store.
     *
     * @param int $id    The row.
     * @param int $bytes The bytes newly stored.
     *
     * @return void
     */
    public function markArchived($id, $bytes)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'archived', `iaBytes` = ?,"
            . " `iaPendingPath` = '' WHERE `iaID` = ? AND `iaState` = 'pending'"
        )->execute([(int)$bytes, (int)$id]);
    }
    /**
     * Marks a pending row broken: its folder is gone and it was never
     * archived.
     *
     * @param int $id The row.
     *
     * @return void
     */
    public function markBroken($id)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'broken'"
            . " WHERE `iaID` = ? AND `iaState` = 'pending'"
        )->execute([(int)$id]);
    }
    /**
     * Marks an archived generation broken: a restore found a store chunk
     * missing or wrong (S3).
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return void
     */
    public function markBrokenArchived($imageID, $generation)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'broken'"
            . " WHERE `iaImageID` = ? AND `iaGeneration` = ? AND `iaState` = 'archived'"
        )->execute([(int)$imageID, (int)$generation]);
    }
    /**
     * Marks the unprotected archived generations of an image beyond the
     * newest $keep as `deleting`. $keep below 1 trims nothing.
     *
     * @param int $imageID The image.
     * @param int $keep    How many unprotected archived generations to keep.
     *
     * @return int How many rows were marked
     */
    public function trim($imageID, $keep)
    {
        return $this->markTrimmed($this->trimCandidates($imageID, $keep));
    }
    /**
     * The archive rows a trim would remove: the unprotected `archived`
     * generations of an image beyond the newest $keep (S5). A protected
     * generation is not a candidate and does not count toward $keep.
     *
     * @param int $imageID The image.
     * @param int $keep    How many unprotected archived generations to keep.
     *
     * @return int[] the iaID values; none when $keep is below 1
     */
    public function trimCandidates($imageID, $keep)
    {
        if ((int)$keep < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            "SELECT `iaID` FROM `imageArchive` WHERE `iaImageID` = ?"
            . " AND `iaState` = 'archived' AND `iaProtected` = 0"
            . " ORDER BY `iaGeneration` DESC"
        );
        $st->execute([(int)$imageID]);
        return array_slice(
            array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN)),
            (int)$keep
        );
    }
    /**
     * Marks some archive rows `deleting`.
     *
     * The statement re-checks the state and the protection, so a protect
     * that lands after trimCandidates() read the row wins (S5).
     *
     * @param int[] $ids The iaID values.
     *
     * @return int How many rows were marked
     */
    public function markTrimmed(array $ids)
    {
        $ids = array_values(array_map('intval', $ids));
        if (count($ids) < 1) {
            return 0;
        }
        $mark = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'deleting'"
            . " WHERE `iaState` = 'archived' AND `iaProtected` = 0 AND `iaID` IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ')'
            // Never a generation with a restore queued, running or placing.
            . ' AND NOT EXISTS (SELECT 1 FROM `imageRestore`'
            . ' WHERE `irSourceImageID` = `iaImageID` AND `irGeneration` = `iaGeneration`'
            . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . '))'
        );
        $mark->execute($ids);
        return $mark->rowCount();
    }
    /**
     * Deletes a `deleting` generation's rows: its manifest rows, then its
     * archive row. The caller has seen its recipe folder gone.
     *
     * @param array $row ['id', 'imageID', 'generation'], from rowsInState().
     *
     * @return void
     */
    public function dropGeneration(array $row)
    {
        self::$DB->link()->prepare(
            'DELETE FROM `imageManifestFiles`'
            . ' WHERE `imfImageID` = ? AND `imfGeneration` = ?'
        )->execute([(int)$row['imageID'], (int)$row['generation']]);
        self::$DB->link()->prepare(
            "DELETE FROM `imageArchive` WHERE `iaID` = ? AND `iaState` = 'deleting'"
        )->execute([(int)$row['id']]);
    }
    /**
     * Every archive row of one image, oldest generation first (S3).
     *
     * @param int $imageID The image.
     *
     * @return array each ['id', 'generation', 'nodeID', 'state', 'bytes',
     *               'created', 'protected', 'label']; ints but the state,
     *               the date, the flag (bool) and the label
     */
    public function forImage($imageID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `iaID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`,'
            . ' `iaCreated`, `iaProtected`, `iaLabel` FROM `imageArchive`'
            . ' WHERE `iaImageID` = ?'
            . ' ORDER BY `iaGeneration`, `iaID`'
        );
        $st->execute([(int)$imageID]);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['iaID'],
                'generation' => (int)$row['iaGeneration'],
                'nodeID' => (int)$row['iaNodeID'],
                'state' => (string)$row['iaState'],
                'bytes' => (int)$row['iaBytes'],
                'created' => (string)$row['iaCreated'],
                'protected' => 1 === (int)$row['iaProtected'],
                'label' => (string)$row['iaLabel']
            ];
        }
        return $rows;
    }
    /**
     * The archive status of some nodes, for the storage overviews (S4).
     *
     * One row per node that holds any imageArchive row, in any state. A node
     * with no row is left out, so the caller can tell "no archive" from "an
     * archive with nothing kept yet".
     *
     * @param int[] $nodeIDs The nodes.
     *
     * @return array nodeID => ['kept' => archived rows, 'size' => their
     *               iaBytes summed and formatted, 'pending' => pending rows]
     */
    public function nodeSummaries(array $nodeIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (!$nodeIDs) {
            return [];
        }
        // The ids are cast to int above, so they are safe to write inline.
        $rows = self::$DB->query(
            'SELECT `iaNodeID` AS `node`, '
            . "SUM(`iaState` = 'archived') AS `kept`, "
            . "SUM(CASE WHEN `iaState` = 'archived' THEN `iaBytes` ELSE 0 END) AS `bytes`, "
            . "SUM(`iaState` = 'pending') AS `pending` "
            . 'FROM `imageArchive` WHERE `iaNodeID` IN ('
            . implode(',', $nodeIDs) . ') GROUP BY `iaNodeID`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row['node']] = [
                'kept' => (int)$row['kept'],
                'size' => self::formatByteSize((int)$row['bytes']),
                'pending' => (int)$row['pending']
            ];
        }
        return $out;
    }
    /**
     * Marks one generation `deleting`, so S2 removes it (S3).
     *
     * One statement, so the checks and the write cannot be split by a
     * rival: a `pending` generation is not touched (the service is still
     * moving it), and neither is a protected one (S5) or one that has a
     * restore `queued`, `running` or `placing`.
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return bool true when the row is now `deleting`
     */
    public function markDeleting($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'deleting'"
            . " WHERE `iaImageID` = ? AND `iaGeneration` = ?"
            . " AND `iaState` IN ('archived', 'broken') AND `iaProtected` = 0"
            . ' AND NOT EXISTS (SELECT 1 FROM `imageRestore`'
            . ' WHERE `irSourceImageID` = ? AND `irGeneration` = ?'
            . ' AND `irState` IN (' . ImageRestoreManager::openStatesSql() . '))'
        );
        $st->execute(
            [(int)$imageID, (int)$generation, (int)$imageID, (int)$generation]
        );
        return $st->rowCount() > 0;
    }
    /**
     * Sets the protection or the label of one generation (S5).
     *
     * One statement on the state, so a trim that marked the row `deleting`
     * first wins: the row is no longer `archived` or `broken`, and nothing
     * is written.
     *
     * @param int         $imageID    The image.
     * @param int         $generation The generation.
     * @param bool|null   $protected  The new flag, or null to leave it.
     * @param string|null $label      The new label, or null to leave it.
     *
     * @return bool true when the row was changed or already held the values
     */
    public function setPolicy($imageID, $generation, $protected, $label)
    {
        $set = [];
        $args = [];
        if (null !== $protected) {
            $set[] = '`iaProtected` = ?';
            $args[] = $protected ? 1 : 0;
        }
        if (null !== $label) {
            $set[] = '`iaLabel` = ?';
            $args[] = (string)$label;
        }
        $args[] = (int)$imageID;
        $args[] = (int)$generation;
        $st = self::$DB->link()->prepare(
            'UPDATE `imageArchive` SET ' . implode(', ', $set)
            . ' WHERE `iaImageID` = ? AND `iaGeneration` = ?'
            . " AND `iaState` IN ('archived', 'broken')"
        );
        $st->execute($args);
        // MySQL counts a row that already holds the values as unchanged, so
        // the caller re-reads the row when this is false.
        return $st->rowCount() > 0;
    }
}
