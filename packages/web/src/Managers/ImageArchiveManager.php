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
use FOG\Items\StorageNode;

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
     * Marks a pending row broken, so it is not archived: its folder is gone,
     * or a capture is about to delete it. A folder that is still at its path,
     * or comes back there, is whole: see putBack().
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
     * Puts a broken row back to pending: its waiting copy is there after all
     * (#3494).
     *
     * @param int $id The row.
     *
     * @return bool true when the row changed
     */
    public function putBack($id)
    {
        $st = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaState` = 'pending'"
            . " WHERE `iaID` = ? AND `iaState` = 'broken' AND `iaPendingPath` <> ''"
        );
        $st->execute([(int)$id]);
        return $st->rowCount() > 0;
    }
    /**
     * The pending paths of the broken rows of every node (#3494). What is at
     * such a path is a whole copy: the capture renames a copy before it
     * deletes it (ImageArchiveStore::DROP).
     *
     * @return string[]
     */
    public function brokenPaths()
    {
        return array_map('strval', self::$DB->link()->query(
            "SELECT `iaPendingPath` FROM `imageArchive`"
            . " WHERE `iaState` = 'broken' AND `iaPendingPath` <> ''"
        )->fetchAll(\PDO::FETCH_COLUMN));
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
     * The unprotected waiting copies of an image on one node, the newest
     * first (#3494): the `pending` rows, and the `broken` ones that still name
     * a pending folder. The capture counts them against the keep number.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The node.
     *
     * @return array each ['id' => int, 'generation' => int, 'broken' => bool,
     *               'pendingPath' => string]
     */
    public function waitingCopies($imageID, $nodeID)
    {
        $st = self::$DB->link()->prepare(
            "SELECT `iaID`, `iaGeneration`, `iaState`, `iaPendingPath` FROM `imageArchive`"
            . " WHERE `iaImageID` = ? AND `iaNodeID` = ?"
            . " AND `iaState` IN ('pending', 'broken') AND `iaPendingPath` <> ''"
            . " AND `iaProtected` = 0 ORDER BY `iaGeneration` DESC"
        );
        $st->execute([(int)$imageID, (int)$nodeID]);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['iaID'],
                'generation' => (int)$row['iaGeneration'],
                'broken' => 'broken' === $row['iaState'],
                'pendingPath' => (string)$row['iaPendingPath']
            ];
        }
        return $rows;
    }
    /**
     * Whether the history has a row of a generation, in any state (#3494).
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return bool
     */
    public function hasGeneration($imageID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `imageArchive` WHERE `iaImageID` = ? AND `iaGeneration` = ?'
        );
        $st->execute([(int)$imageID, (int)$generation]);
        return (int)$st->fetchColumn() > 0;
    }
    /**
     * Deletes the row of a waiting copy. The caller marked it broken, then
     * has seen its pending folder gone (#3494).
     *
     * @param int $id The row.
     *
     * @return void
     */
    public function dropBroken($id)
    {
        self::$DB->link()->prepare(
            "DELETE FROM `imageArchive` WHERE `iaID` = ? AND `iaState` = 'broken'"
        )->execute([(int)$id]);
    }
    /**
     * The `pending` rows of every other node (#3494).
     *
     * @param int[] $nodeIDs The nodes to leave out.
     *
     * @return array each ['id' => int, 'nodeID' => int, 'pendingPath' => string,
     *               'created' => string]
     */
    public function pendingElsewhere(array $nodeIDs)
    {
        $nodeIDs = array_map('intval', $nodeIDs);
        $rows = [];
        $st = self::$DB->link()->query(
            "SELECT `iaID`, `iaNodeID`, `iaPendingPath`, `iaCreated` FROM `imageArchive`"
            . " WHERE `iaState` = 'pending' ORDER BY `iaID`"
        );
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!in_array((int)$row['iaNodeID'], $nodeIDs, true)) {
                $rows[] = [
                    'id' => (int)$row['iaID'],
                    'nodeID' => (int)$row['iaNodeID'],
                    'pendingPath' => (string)$row['iaPendingPath'],
                    'created' => (string)$row['iaCreated']
                ];
            }
        }
        return $rows;
    }
    /**
     * Gives a waiting copy to another node, only while it still waits and
     * still belongs to the first one (#3494).
     *
     * @param int $id   The row.
     * @param int $from The node it must belong to.
     * @param int $to   The node that gets it.
     *
     * @return bool true when the row changed
     */
    public function takeOver($id, $from, $to)
    {
        $st = self::$DB->link()->prepare(
            "UPDATE `imageArchive` SET `iaNodeID` = ?"
            . " WHERE `iaID` = ? AND `iaNodeID` = ? AND `iaState` = 'pending'"
        );
        $st->execute([(int)$to, (int)$id, (int)$from]);
        return $st->rowCount() > 0;
    }
    /**
     * What tells the only copy of a generation from a leftover in the pending
     * folder (#3494): the images by path, and the generations whose history
     * entry is past `pending`.
     *
     * Every image counts, whatever its groups or its site: keeping too much
     * only leaves a folder, keeping too little deletes a copy.
     *
     * @return array [path as StorageNode::plainPath() gives it => int[] image
     *               ids, "<imageID>/<generation>" => true]
     */
    public function pathsAndSettled()
    {
        $paths = [];
        $st = self::$DB->link()->query('SELECT `imageID`, `imagePath` FROM `images`');
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $paths[StorageNode::plainPath((string)$row['imagePath'])][] = (int)$row['imageID'];
        }
        $settled = [];
        $st = self::$DB->link()->query(
            "SELECT `iaImageID`, `iaGeneration` FROM `imageArchive` WHERE `iaState` <> 'pending'"
        );
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $settled[(int)$row['iaImageID'] . '/' . (int)$row['iaGeneration']] = true;
        }
        return [$paths, $settled];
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
     * The sweep time of the store statistics row of some nodes (S6).
     *
     * @param int[] $nodeIDs The nodes.
     *
     * @return array nodeID => iasAt; a node with no row is left out
     */
    public function statsAt(array $nodeIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (count($nodeIDs) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT `iasNodeID`, `iasAt` FROM `imageArchiveStats` WHERE `iasNodeID` IN ('
            . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
        );
        $st->execute($nodeIDs);
        $at = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $at[(int)$row['iasNodeID']] = (int)$row['iasAt'];
        }
        return $at;
    }
    /**
     * Writes the store statistics row of each node, whole (S6). The nodes
     * share one ftppath, so they share one store and get the same numbers.
     * REPLACE works on MySQL, MariaDB and SQLite alike.
     *
     * @param int[] $nodeIDs The nodes.
     * @param array $stats   ['chunks', 'bytes', 'logical', 'at'], ints, from
     *                       ImageArchiveStore::readStats().
     *
     * @return void
     */
    public function writeStats(array $nodeIDs, array $stats)
    {
        $st = self::$DB->link()->prepare(
            'REPLACE INTO `imageArchiveStats`'
            . ' (`iasNodeID`, `iasChunks`, `iasBytes`, `iasLogical`, `iasAt`)'
            . ' VALUES (?, ?, ?, ?, ?)'
        );
        foreach (array_unique(array_map('intval', $nodeIDs)) as $nodeID) {
            $st->execute(
                [
                    $nodeID,
                    (int)$stats['chunks'],
                    (int)$stats['bytes'],
                    (int)$stats['logical'],
                    (int)$stats['at']
                ]
            );
        }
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
     * Each node also gets `store` (S6): what the chunk store on its ftppath
     * costs, from its imageArchiveStats row, or null when it has none.
     *
     * @return array nodeID => ['kept' => archived rows, 'size' => their
     *               iaBytes summed and formatted, 'pending' => pending rows,
     *               'store' => null or ['bytes' => formatted size on disk,
     *               'chunks' => int, 'saving' => int percent or null]]
     */
    public function nodeSummaries(array $nodeIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (!$nodeIDs) {
            return [];
        }
        // The ids are cast to int above, so they are safe to write inline.
        // One statement: the archive counts per node, with the node's store
        // statistics joined on.
        $rows = self::$DB->query(
            'SELECT `a`.*, `s`.`iasChunks` AS `chunks`, `s`.`iasBytes` AS `storeBytes`, '
            . '`s`.`iasLogical` AS `logical` FROM (SELECT `iaNodeID` AS `node`, '
            . "SUM(`iaState` = 'archived') AS `kept`, "
            . "SUM(CASE WHEN `iaState` = 'archived' THEN `iaBytes` ELSE 0 END) AS `bytes`, "
            . "SUM(`iaState` = 'pending') AS `pending` "
            . 'FROM `imageArchive` WHERE `iaNodeID` IN ('
            . implode(',', $nodeIDs) . ') GROUP BY `iaNodeID`) AS `a` '
            . 'LEFT JOIN `imageArchiveStats` AS `s` ON `s`.`iasNodeID` = `a`.`node`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $store = null;
            if (null !== $row['chunks']) {
                $bytes = (int)$row['storeBytes'];
                $logical = (int)$row['logical'];
                // A saving only means something against a known, larger
                // full size; otherwise the line ends at the chunk count.
                $store = [
                    'bytes' => self::formatByteSize($bytes),
                    'chunks' => (int)$row['chunks'],
                    'saving' => $logical > 0 && $bytes <= $logical
                        ? 100 - (int)round(100 * $bytes / $logical)
                        : null
                ];
            }
            $out[(int)$row['node']] = [
                'kept' => (int)$row['kept'],
                'size' => self::formatByteSize((int)$row['bytes']),
                'pending' => (int)$row['pending'],
                'store' => $store
            ];
        }
        return $out;
    }
    /**
     * The archive line of one node's summary, translated whole (S6): the
     * line of S4, then the store size and chunk count when the node has
     * store statistics, then the saving when there is one.
     *
     * @param array $summary One value of nodeSummaries().
     *
     * @return string
     */
    public static function summaryText(array $summary)
    {
        $store = $summary['store'] ?? null;
        if (!is_array($store)) {
            $text = _('Archive: {kept} kept, {size}; {pending} waiting');
        } elseif (null === $store['saving']) {
            $text = _('Archive: {kept} kept, {size}; {pending} waiting; store {bytes} on disk, {chunks} chunks');
        } else {
            $text = _('Archive: {kept} kept, {size}; {pending} waiting; store {bytes} on disk, {chunks} chunks, saving {pct}% against full copies');
        }
        return strtr(
            $text,
            [
                '{kept}' => (string)$summary['kept'],
                '{size}' => (string)$summary['size'],
                '{pending}' => (string)$summary['pending'],
                '{bytes}' => (string)($store['bytes'] ?? ''),
                '{chunks}' => (string)($store['chunks'] ?? ''),
                '{pct}' => (string)($store['saving'] ?? '')
            ]
        );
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
