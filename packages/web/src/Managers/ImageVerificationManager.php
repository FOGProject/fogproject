<?php
/**
 * Image verification manager class
 *
 * PHP version 7.4+
 *
 * @category ImageVerificationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Util\ImageIntegrity;

/**
 * Image verification manager class
 *
 * Reads and writes the imageVerifications rows (schema step 519, #2429). The
 * unique key is (ivImageID, ivNodeID): one row for each image and node.
 *
 * @category ImageVerificationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageVerificationManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'imageVerifications';
    /**
     * Days a SCHEDULED flag stays work (see _openFlagSql()).
     *
     * @var int
     */
    const SCHEDULED_DAYS = 7;
    /**
     * The repairs of one copy at one generation before the replicator stops
     * deleting and recopying it (IMAGEVERIFYREPAIR, #2429).
     *
     * @var int
     */
    const REPAIR_MAX_ATTEMPTS = 3;
    /**
     * The friendly names record() accepts, and their columns.
     *
     * @var array
     */
    const COLUMNS = [
        'generation' => 'ivGeneration',
        'state' => 'ivState',
        'requested' => 'ivRequested',
        'lastAttempt' => 'ivLastAttempt',
        'lastSuccess' => 'ivLastSuccess',
        'lastSuccessGeneration' => 'ivLastSuccessGeneration',
        // When the bytes were last read: the validity period (#2429).
        'readAt' => 'ivReadAt',
        // The repair window and the attempt count (IMAGEVERIFYREPAIR, #2429).
        'repairAt' => 'ivRepairAt',
        'repairAttempts' => 'ivRepairAttempts',
        'duration' => 'ivDuration',
        'failures' => 'ivFailures',
        'message' => 'ivMessage',
    ];
    /**
     * Did an administrator ask for a verify of this image on this node?
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return bool
     */
    public function isRequested($imageID, $nodeID)
    {
        return ImageIntegrity::REQUESTED === $this->requestedFlag($imageID, $nodeID);
    }
    /**
     * The ivRequested value of one image on one node.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return int 0 for none or no row, else ImageIntegrity::REQUESTED or DUE
     */
    public function requestedFlag($imageID, $nodeID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ivRequested` FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
        );
        $st->execute([(int)$imageID, (int)$nodeID]);
        return (int)$st->fetchColumn();
    }
    /**
     * Is the stored state of this image on this node Failed at this generation?
     *
     * Only the stored state 'failed' at the image's current generation counts.
     * Stale, Expired, Not Verified, Unavailable and no row all answer false,
     * so nothing changes where FOGImageVerify has not recorded Failed. The
     * replicator asks this of its own (source) node before it copies anything.
     *
     * @param int $imageID    The image.
     * @param int $nodeID     The storage node.
     * @param int $generation The image's generation now.
     *
     * @return bool
     */
    public function sourceFailed($imageID, $nodeID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivState` = ? AND `ivGeneration` = ?'
        );
        $st->execute([
            (int)$imageID,
            (int)$nodeID,
            ImageIntegrity::FAILED,
            (int)$generation
        ]);
        return false !== $st->fetchColumn();
    }
    /**
     * Writes the result for one image on one node, creating the row if needed.
     *
     * Only the keys in $values are written. A null value writes SQL NULL
     * (ivLastAttempt, ivLastSuccess and ivFailures take it).
     *
     * With $unlessRepairedAfter, an existing row is changed only if its
     * ivRepairAt is NULL or before that time (IMAGEVERIFYREPAIR, #2429). A
     * pass that began reading at that time has read a file the replicator has
     * since deleted, so its Verified result must not overwrite the Pending
     * state markRepairing() set. The test is part of the one upsert, so a
     * mark that lands between the read of the row and the write cannot be
     * missed. A row that does not exist is created. The repair columns are
     * written last, so every other column is tested against the old
     * ivRepairAt.
     *
     * @param int         $imageID            The image.
     * @param int         $nodeID             The storage node.
     * @param array       $values             friendly name (see COLUMNS) => value
     * @param string|null $unlessRepairedAfter Y-m-d H:i:s on the database clock
     *                                         (dbNow() from before the read);
     *                                         null writes always.
     *
     * @return void
     */
    public function record(
        $imageID,
        $nodeID,
        array $values,
        $unlessRepairedAfter = null
    ) {
        $cols = ['`ivImageID`', '`ivNodeID`'];
        $args = [(int)$imageID, (int)$nodeID];
        $upd = [];
        $updLast = [];
        $updArgs = [];
        // Strict <: a mark in the same second as the pass start cannot be
        // told from one made before the read, so the result is withheld and
        // the next look reads again (as clearRequested() does).
        $guard = '(`ivRepairAt` IS NULL OR `ivRepairAt` < ?)';
        // A new generation starts the repair count and the repair window over
        // (IMAGEVERIFYREPAIR, #2429): they describe the old capture. This
        // must come before the ivGeneration assignment below. MySQL and
        // MariaDB evaluate the assignments left to right, so ivGeneration
        // still holds the old value here. A caller that sets the repair
        // columns itself (a Verified result clears them) is left alone.
        if (array_key_exists('generation', $values)
            && !array_key_exists('repairAt', $values)
            && !array_key_exists('repairAttempts', $values)
        ) {
            $upd[] = '`ivRepairAttempts` = IF(`ivGeneration` <> VALUES(`ivGeneration`), 0, `ivRepairAttempts`)';
            $upd[] = '`ivRepairAt` = IF(`ivGeneration` <> VALUES(`ivGeneration`), NULL, `ivRepairAt`)';
        }
        foreach (self::COLUMNS as $name => $column) {
            if (!array_key_exists($name, $values)) {
                continue;
            }
            $cols[] = '`' . $column . '`';
            $args[] = $values[$name];
            if (null === $unlessRepairedAfter) {
                $upd[] = '`' . $column . '` = VALUES(`' . $column . '`)';
                continue;
            }
            $set = '`' . $column . '` = IF(' . $guard . ', VALUES(`'
                . $column . '`), `' . $column . '`)';
            if (in_array($column, ['ivRepairAt', 'ivRepairAttempts'], true)) {
                $updLast[] = $set;
            } else {
                $upd[] = $set;
                $updArgs[] = (string)$unlessRepairedAfter;
            }
        }
        // The repair columns last, each with its own copy of the time.
        foreach ($updLast as $set) {
            $upd[] = $set;
            $updArgs[] = (string)$unlessRepairedAfter;
        }
        $sql = 'INSERT INTO `imageVerifications` (' . implode(',', $cols) . ')'
            . ' VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        if ($upd) {
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(',', $upd);
        }
        self::$DB->link()->prepare($sql)->execute(
            array_merge($args, $updArgs)
        );
    }
    /**
     * Was the copy marked as repairing at or after a time?
     *
     * Read after a guarded record(), to tell the pass whether its result was
     * written. Not atomic with that write: a mark that lands in between gives
     * a true answer for a write that did happen, which only makes the pass
     * skip its flag clear (the mark set DUE, so the next look runs anyway).
     *
     * @param int    $imageID The image.
     * @param int    $nodeID  The storage node.
     * @param string $time    dbNow() from before the pass read the files.
     *
     * @return bool
     */
    public function repairedAfter($imageID, $nodeID, $time)
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivRepairAt` IS NOT NULL AND `ivRepairAt` >= ?'
        );
        $st->execute([(int)$imageID, (int)$nodeID, (string)$time]);
        return false !== $st->fetchColumn();
    }
    /**
     * The time on the database server.
     *
     * A request sets ivRequestedAt with NOW() on the database, and a pass
     * compares it with this value, so both come from one clock. A web server
     * and a storage node do not share one.
     *
     * @return string Y-m-d H:i:s
     */
    public function dbNow()
    {
        return (string)self::$DB->link()->query('SELECT NOW()')->fetchColumn();
    }
    /**
     * The WHERE test for a flag the 60 second look serves.
     *
     * A REQUESTED is always work. A DUE is work for $dueSeconds after the
     * replicator set it, then the full pass alone serves the image. Without
     * that limit a due flag on an image no full pass reaches (disabled, taken
     * out of the group, or on a node no machine runs) stays set, and every
     * look reads every node for it.
     *
     * @param int $dueSeconds How long a DUE stays work: the full pass interval.
     *
     * @return string
     */
    private static function _openFlagSql($dueSeconds)
    {
        // A SCHEDULED is work for SCHEDULED_DAYS after the schedule set it,
        // so a flag on an image no pass reaches cannot keep the look busy.
        return '(`ivRequested` = ' . ImageIntegrity::REQUESTED
            . ' OR (`ivRequested` = ' . ImageIntegrity::DUE
            . ' AND `ivRequestedAt` > NOW() - INTERVAL '
            . max(0, (int)$dueSeconds) . ' SECOND)'
            . ' OR (`ivRequested` = ' . ImageIntegrity::SCHEDULED
            . ' AND `ivRequestedAt` > NOW() - INTERVAL '
            . self::SCHEDULED_DAYS . ' DAY))';
    }
    /**
     * Is any verify request open, on any node?
     *
     * @param int $dueSeconds How long a DUE stays work (_openFlagSql()).
     *
     * @return bool
     */
    public function anyRequested($dueSeconds)
    {
        return false !== self::$DB->link()->query(
            'SELECT 1 FROM `imageVerifications` WHERE '
            . self::_openFlagSql($dueSeconds) . ' LIMIT 1'
        )->fetchColumn();
    }
    /**
     * The images with a verify request on one node.
     *
     * @param int $nodeID     The storage node.
     * @param int $dueSeconds How long a DUE stays work (_openFlagSql()).
     *
     * @return array The image ids, an administrator's request first, then the
     *               scheduled ones, then the due ones.
     */
    public function requestedImageIDs($nodeID, $dueSeconds)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ivImageID` FROM `imageVerifications`'
            . ' WHERE `ivNodeID` = ? AND ' . self::_openFlagSql($dueSeconds)
            . ' ORDER BY FIELD(`ivRequested`, ' . ImageIntegrity::REQUESTED
            . ', ' . ImageIntegrity::SCHEDULED . ', ' . ImageIntegrity::DUE
            . '), `ivImageID`'
        );
        $st->execute([(int)$nodeID]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }
    /**
     * Marks an image due for a check on a node, after the replicator
     * recopied a file of it there (#2429).
     *
     * ivRequested is 0 for nothing, ImageIntegrity::REQUESTED for an
     * administrator's request (a pass hashes every file again, and the row
     * shows Pending) and ImageIntegrity::DUE: the pass hashes only the files
     * that changed. The row is created when the node has none. One
     * statement, so it never lowers a REQUESTED or a SCHEDULED to a DUE: a
     * recopy during a scheduled check must keep the forced re-read, or the
     * readAt stays old and the copy goes Expired. The time is always
     * now, even for a REQUESTED: a forced pass that began before the recopy
     * then cannot clear the mark (clearRequested()). ivState is not touched,
     * so a due row keeps its last state.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return void
     */
    public function markDue($imageID, $nodeID)
    {
        $req = ImageIntegrity::REQUESTED;
        $sched = ImageIntegrity::SCHEDULED;
        $due = ImageIntegrity::DUE;
        self::$DB->link()->prepare(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`, `ivRequested`, `ivRequestedAt`)'
            . ' VALUES (?, ?, ' . $due . ', NOW())'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `ivRequestedAt` = NOW(),'
            . ' `ivRequested` = IF(`ivRequested` IN (' . $req . ', ' . $sched
            . '), `ivRequested`, ' . $due . ')'
        )->execute([(int)$imageID, (int)$nodeID]);
    }
    /**
     * Marks a target copy as being repaired, after the replicator deleted or
     * recopied a file of it there (IMAGEVERIFYREPAIR, #2429).
     *
     * markDue() keeps the row's state, so a Verified copy stayed eligible
     * under Require Verified while a file of it was gone. With repair on the
     * file really is gone, so the state is Pending, which Require Verified
     * refuses. One statement:
     *  - ivState is Pending;
     *  - ivRequested rises to DUE, and never lowers a REQUESTED or a
     *    SCHEDULED (the same IF as markDue());
     *  - ivRepairAt is now: the repair window opens (ImageVerify::serveImage()
     *    records only a Verified result in it);
     *  - ivRepairAttempts is one more. Attempts count for one generation: a
     *    row of another generation starts at 0 and takes the image's
     *    generation, so the count is not wiped by the first result record()
     *    writes for a row that had none.
     *
     * The assignments run left to right, so ivGeneration is compared before
     * it is set.
     *
     * @param int      $imageID    The image.
     * @param int      $nodeID     The storage node.
     * @param int|null $generation The image's generation now; null leaves the
     *                             row's generation and its count as they are.
     *
     * @return void
     */
    public function markRepairing($imageID, $nodeID, $generation = null)
    {
        $req = ImageIntegrity::REQUESTED;
        $sched = ImageIntegrity::SCHEDULED;
        $due = ImageIntegrity::DUE;
        $args = [(int)$imageID, (int)$nodeID];
        $genCol = '';
        $genVal = '';
        $reset = '';
        if (null !== $generation) {
            // A new row takes the generation. An old row restarts its count
            // for a new generation, then stores it. Both come before the
            // count is raised below.
            $genCol = ' `ivGeneration`,';
            $genVal = ' ?,';
            $args[] = (int)$generation;
            $reset = ' `ivRepairAttempts` = IF(`ivGeneration` <> ?, 0, '
                . '`ivRepairAttempts`), `ivGeneration` = ?,';
            $args[] = (int)$generation;
            $args[] = (int)$generation;
        }
        self::$DB->link()->prepare(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`,' . $genCol . ' `ivState`,'
            . ' `ivRequested`, `ivRequestedAt`, `ivRepairAt`,'
            . ' `ivRepairAttempts`)'
            . ' VALUES (?, ?,' . $genVal . ' \'' . ImageIntegrity::PENDING
            . '\', ' . $due . ', NOW(), NOW(), 1)'
            . ' ON DUPLICATE KEY UPDATE'
            . $reset
            . ' `ivState` = \'' . ImageIntegrity::PENDING . '\','
            . ' `ivRequestedAt` = NOW(),'
            . ' `ivRequested` = IF(`ivRequested` IN (' . $req . ', ' . $sched
            . '), `ivRequested`, ' . $due . '),'
            . ' `ivRepairAt` = NOW(),'
            . ' `ivRepairAttempts` = `ivRepairAttempts` + 1'
        )->execute($args);
    }
    /**
     * The repair attempts of one copy at one generation.
     *
     * @param int $imageID    The image.
     * @param int $nodeID     The storage node.
     * @param int $generation The image's generation now.
     *
     * @return int 0 for no row, and for a row of another generation
     */
    public function repairAttempts($imageID, $nodeID, $generation)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ivRepairAttempts` FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivGeneration` = ?'
        );
        $st->execute([(int)$imageID, (int)$nodeID, (int)$generation]);
        return (int)$st->fetchColumn();
    }
    /**
     * Is the repair window of one copy open?
     *
     * Open while ivRepairAt is younger than $seconds, on the database clock.
     * A copy that was not recopied has no ivRepairAt: closed.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     * @param int $seconds The window: the full pass interval.
     *
     * @return bool
     */
    public function repairWindowOpen($imageID, $nodeID, $seconds)
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivRepairAt` IS NOT NULL'
            . ' AND `ivRepairAt` > NOW() - INTERVAL '
            . max(0, (int)$seconds) . ' SECOND'
        );
        $st->execute([(int)$imageID, (int)$nodeID]);
        return false !== $st->fetchColumn();
    }
    /**
     * Lowers a SCHEDULED flag to DUE, after a scheduled pass read every file
     * but a young one (#2429).
     *
     * The WHERE keeps it to a SCHEDULED row, so an administrator's request
     * that arrived meanwhile (REQUESTED) is never lowered. The time is now,
     * so the DUE stays work for a full pass interval (_openFlagSql()).
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return void
     */
    public function demoteScheduled($imageID, $nodeID)
    {
        self::$DB->link()->prepare(
            'UPDATE `imageVerifications`'
            . ' SET `ivRequested` = ' . ImageIntegrity::DUE
            . ', `ivRequestedAt` = NOW()'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivRequested` = ' . ImageIntegrity::SCHEDULED
        )->execute([(int)$imageID, (int)$nodeID]);
    }
    /**
     * Marks every enabled image of each node's storage group as scheduled for
     * a full re-read (IMAGEVERIFYSCHEDULE, #2429).
     *
     * One statement: it creates the row a copy does not have yet, and for a
     * row that exists it sets ivRequested to SCHEDULED, but keeps a
     * REQUESTED, which a pass serves first and which shows Pending. It does
     * not write ivState. request() sets Pending, and Require Verified refuses
     * a Pending copy, so a scheduled check must not go through it: deploys
     * keep working while the files are read again.
     *
     * @param int[] $nodeIDs The storage nodes this service is.
     *
     * @return void
     */
    public function markScheduled(array $nodeIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (!$nodeIDs) {
            return;
        }
        $req = ImageIntegrity::REQUESTED;
        $sched = ImageIntegrity::SCHEDULED;
        // The ids are cast to int above, so they are safe to write inline.
        self::$DB->link()->exec(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`, `ivRequested`, `ivRequestedAt`)'
            . ' SELECT `images`.`imageID`, `nfsGroupMembers`.`ngmID`, '
            . $sched . ', NOW()'
            . ' FROM `nfsGroupMembers`'
            . ' JOIN `imageGroupAssoc` ON `imageGroupAssoc`.`igaStorageGroupID`'
            . ' = `nfsGroupMembers`.`ngmGroupID`'
            . ' JOIN `images` ON `images`.`imageID` = `imageGroupAssoc`.`igaImageID`'
            . ' WHERE `nfsGroupMembers`.`ngmID` IN (' . implode(',', $nodeIDs) . ')'
            . " AND `images`.`imageEnabled` = '1'"
            . ' GROUP BY `images`.`imageID`, `nfsGroupMembers`.`ngmID`'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `ivRequestedAt` = NOW(),'
            . ' `ivRequested` = IF(`ivRequested` = ' . $req . ', ' . $req
            . ', ' . $sched . ')'
        );
    }
    /**
     * Clears the request flag a pass has served.
     *
     * A request that came in after the pass began is not served by it, so
     * its flag stays. NOW() has a one-second resolution, so a request in the
     * same second as the pass start also stays: the next pass serves it. A
     * row with no request time (a flag set by hand) clears.
     *
     * @param int    $imageID   The image.
     * @param int    $nodeID    The storage node.
     * @param string $passStart dbNow() from before the pass read the flag.
     *
     * @return void
     */
    public function clearRequested($imageID, $nodeID, $passStart)
    {
        self::$DB->link()->prepare(
            'UPDATE `imageVerifications` SET `ivRequested` = 0'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND (`ivRequestedAt` IS NULL OR `ivRequestedAt` < ?)'
        )->execute([(int)$imageID, (int)$nodeID, (string)$passStart]);
    }
    /**
     * The count of each derived state for each of several nodes.
     *
     * One grouped read of the rows, then the counting happens here through
     * ImageIntegrity::derive(), so a derived state (Stale) is right and a
     * SQL GROUP BY on ivState cannot miscount it. A copy with no row counts as
     * Not Verified. Only state counts leave: no message, no file path.
     *
     * @param int[] $nodeIDs  The storage nodes.
     * @param int[] $imageIDs The images each node is expected to hold.
     *
     * @return array nodeID => [state => count], zero counts omitted. Every
     *               node asked for is a key, with [] when there is no image.
     */
    public function nodeSummaries(array $nodeIDs, array $imageIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        $imageIDs = array_values(array_unique(array_map('intval', $imageIDs)));
        $out = [];
        foreach ($nodeIDs as $nodeID) {
            $out[$nodeID] = [];
        }
        if (!$nodeIDs || !$imageIDs) {
            return $out;
        }
        // The ids are cast to int above, so they are safe to write inline.
        $rows = self::$DB->query(
            'SELECT `imageVerifications`.`ivNodeID` AS `node`, '
            . '`imageVerifications`.`ivImageID` AS `image`, '
            . '`imageVerifications`.`ivState` AS `state`, '
            . '`imageVerifications`.`ivGeneration` AS `gen`, '
            . '`imageVerifications`.`ivReadAt` AS `readat`, '
            . '`images`.`imageGeneration` AS `imggen` '
            . 'FROM `imageVerifications` JOIN `images` ON '
            . '`images`.`imageID` = `imageVerifications`.`ivImageID` '
            . 'WHERE `imageVerifications`.`ivNodeID` IN ('
            . implode(',', $nodeIDs) . ') AND `imageVerifications`.`ivImageID` IN ('
            . implode(',', $imageIDs) . ')'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $rows = is_array($rows) ? $rows : [];
        $seen = [];
        // Once for all rows: the validity cutoff, so a Verified copy read too
        // long ago counts as Expired, as on the Integrity tab.
        $cutoff = ImageIntegrity::validCutoff();
        foreach ($rows as $row) {
            $nodeID = (int)$row['node'];
            $state = ImageIntegrity::deriveRow(
                $row,
                (int)$row['imggen'],
                $cutoff
            );
            $out[$nodeID][$state] = ($out[$nodeID][$state] ?? 0) + 1;
            $seen[$nodeID] = ($seen[$nodeID] ?? 0) + 1;
        }
        // An image with no row on a node is Not Verified.
        foreach ($nodeIDs as $nodeID) {
            $missing = count($imageIDs) - ($seen[$nodeID] ?? 0);
            if ($missing > 0) {
                $out[$nodeID][ImageIntegrity::NOT_VERIFIED] = (
                    $out[$nodeID][ImageIntegrity::NOT_VERIFIED] ?? 0
                ) + $missing;
            }
        }
        return $out;
    }
}
