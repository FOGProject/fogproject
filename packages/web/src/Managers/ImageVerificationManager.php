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
use FOG\Items\Image;
use FOG\Service\ImagePull;
use FOG\Service\NodeWrites;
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
     * Each copy that ends by itself counts, also one that ends with an error,
     * for example on a bad or a full disk. A copy that was interrupted uses
     * up no attempt (#4439): the next mark continues the same one
     * (markRepairing()). A copy that a refusal stopped gets its attempt back
     * (markRefused(), #4446).
     *
     * @var int
     */
    const REPAIR_MAX_ATTEMPTS = 3;
    /**
     * The states of a copy whose repair is open (isOpenRepair()).
     *
     * A mark makes the row Pending. When a copy runs longer than the window,
     * a full pass can record Unavailable, because lftp still writes a file.
     * That says nothing about the repair, and it keeps ivRepairAt.
     *
     * @var string[]
     */
    const OPEN_REPAIR_STATES = [ImageIntegrity::PENDING, ImageIntegrity::UNAVAILABLE];
    /**
     * The time of the last mark on a row whose ivRepairAt is set (#4321).
     *
     * A mark inside an open window can leave ivRepairAt where it is, but
     * every mark moves ivRequestedAt. A verify request moves it too: a pass
     * that began before the request then writes nothing in the window, and
     * the next look serves the request.
     *
     * @var string
     */
    const LAST_MARK_SQL = 'GREATEST(`ivRepairAt`, IFNULL(`ivRequestedAt`, `ivRepairAt`))';
    /**
     * The ivFailures of a copy that markRefused() stopped (#3834): an empty
     * list. A check stores its problems (ImageIntegrity::encodeFailures()), and
     * a pull that failed stores STOPPED.
     *
     * @var string
     */
    const REFUSED = '[]';
    /**
     * The ivFailures of a failure with no list of problems: a pull that
     * stopped (#4329).
     *
     * @var string
     */
    const STOPPED = '{"count":0,"items":[]}';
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
     * Did this image on this node fail its last check at this generation?
     *
     * The stored state 'failed' at the image's current generation counts. So
     * does any later state but 'verified' while the row still has the
     * failures of that check: the replicator marked the copy
     * (markRepairing()), a person asked for a check
     * (ImageIntegrity::request()), or a check could not read the files
     * (record()). No check has passed since. With no such failures, Stale,
     * Expired, Not Verified, Unavailable and no row all answer false, so
     * nothing changes where FOGImageVerify has not recorded Failed. A refusal
     * (REFUSED) that a request for a check left behind is no failure. The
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
            . ' AND `ivGeneration` = ?'
            . ' AND (`ivState` = ? OR (`ivState` <> ? AND `ivFailures` <> ?))'
        );
        $st->execute([
            (int)$imageID,
            (int)$nodeID,
            (int)$generation,
            ImageIntegrity::FAILED,
            ImageIntegrity::VERIFIED,
            self::REFUSED
        ]);
        return false !== $st->fetchColumn();
    }
    /**
     * What the row of one image on one node says now, before a result is
     * written over it (the audit rows of #2429 compare against it).
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return array|null state, generation, requested (0, or a constant of
     *                    ImageIntegrity), lastSuccessGeneration, repairAt (null when no repair
     *                    window was opened), repairAttempts and readAt (null
     *                    when it is not known when the files were read); null
     *                    when there is no row
     */
    public function currentRow($imageID, $nodeID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ivState`, `ivGeneration`, `ivRequested`, `ivRepairAt`,'
            . ' `ivRepairAttempts`, `ivLastSuccessGeneration`, `ivReadAt`'
            . ' FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
        );
        $st->execute([(int)$imageID, (int)$nodeID]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'state' => (string)$row['ivState'],
            'generation' => (int)$row['ivGeneration'],
            'requested' => (int)$row['ivRequested'],
            'lastSuccessGeneration' => (int)$row['ivLastSuccessGeneration'],
            'repairAt' => $row['ivRepairAt'],
            'repairAttempts' => (int)$row['ivRepairAttempts'],
            'readAt' => $row['ivReadAt']
        ];
    }
    /**
     * Writes the result for one image on one node, creating the row if needed.
     *
     * Only the keys in $values are written. A null value writes SQL NULL
     * (ivLastAttempt, ivLastSuccess and ivFailures take it).
     *
     * With $unlessRepairedAfter, an existing row is changed only if no repair
     * mark is open on it, or the last mark (LAST_MARK_SQL) was before that
     * time (#2429, #4321). A pass that began reading at that time has read a
     * file the replicator has since deleted, so its Verified result must not
     * overwrite the Pending state markRepairing() set. The test is part of
     * the one upsert, so a mark that lands between the read of the row and
     * the write cannot be missed. A row that does not exist is created. The repair columns are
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
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server; false when that did not accept it.
     */
    public function record(
        $imageID,
        $nodeID,
        array $values,
        $unlessRepairedAfter = null
    ) {
        // A storage node writes nothing (#2988, ADR 0062): the main server
        // writes the row, after it checks that the key may write this one.
        if (!NodeWrites::route(
            [
                'op' => 'verify',
                'kind' => 'record',
                'image' => (int)$imageID,
                'node' => (int)$nodeID,
                'values' => $values,
                'unless' => null === $unlessRepairedAfter ? null : (string)$unlessRepairedAfter,
            ],
            $answer
        )) {
            return NodeWrites::accepted($answer) ? 0 : false;
        }
        $cols = ['`ivImageID`', '`ivNodeID`'];
        $args = [(int)$imageID, (int)$nodeID];
        $upd = [];
        $updLast = [];
        $updArgs = [];
        // Strict <: a mark in the same second as the pass start cannot be
        // told from one made before the read, so the result is withheld and
        // the next look reads again (as clearRequested() does).
        $guard = '(`ivRepairAt` IS NULL OR ' . self::LAST_MARK_SQL . ' < ?)';
        // A new generation starts the repair count and the repair window over
        // (IMAGEVERIFYREPAIR, #2429): they describe the old capture. This
        // must come before the ivGeneration assignment below. MySQL and
        // MariaDB evaluate the assignments left to right, so ivGeneration
        // still holds the old value here. A caller that sets the repair
        // columns itself is left alone, for each column: a Verified result
        // clears both, and a Failed result after the window clears the
        // window and keeps the count (the cap holds).
        if (array_key_exists('generation', $values)
            && !array_key_exists('repairAttempts', $values)
        ) {
            $upd[] = '`ivRepairAttempts` = IF(`ivGeneration` <> VALUES(`ivGeneration`), 0, `ivRepairAttempts`)';
        }
        if (array_key_exists('generation', $values)
            && !array_key_exists('repairAt', $values)
        ) {
            $upd[] = '`ivRepairAt` = IF(`ivGeneration` <> VALUES(`ivGeneration`), NULL, `ivRepairAt`)';
        }
        // A failure is known until a check passes or a new capture comes
        // (sourceFailed()). A check that could not tell (Unavailable, Not
        // Verified) says nothing about it, so it keeps the list. Before the
        // ivGeneration assignment, as above.
        $state = $values['state'] ?? null;
        $keepFailures = array_key_exists('failures', $values)
            && null !== $state
            && !in_array($state, [ImageIntegrity::VERIFIED, ImageIntegrity::FAILED], true);
        if ($keepFailures && array_key_exists('generation', $values)) {
            $upd[] = '`ivFailures` = IF(`ivGeneration` = VALUES(`ivGeneration`), `ivFailures`, VALUES(`ivFailures`))';
        }
        // Failed with no list of problems (a pull that stopped) is a failure
        // too. It keeps the problems that a check found: a refusal replaces
        // STOPPED, but not those (_keepsSql()).
        $stopped = ImageIntegrity::FAILED === $state
            && array_key_exists('failures', $values)
            && null === $values['failures'];
        if ($stopped) {
            $values['failures'] = self::STOPPED;
            $set = (array_key_exists('generation', $values) ? '`ivGeneration` = VALUES(`ivGeneration`) AND ' : '')
                . "`ivFailures` <> '" . self::REFUSED . "'";
            $set = 'IF(' . $set . ', `ivFailures`, VALUES(`ivFailures`))';
            if (null !== $unlessRepairedAfter) {
                $set = 'IF(' . $guard . ', ' . $set . ', `ivFailures`)';
                $updArgs[] = (string)$unlessRepairedAfter;
            }
            $upd[] = '`ivFailures` = ' . $set;
        }
        foreach (self::COLUMNS as $name => $column) {
            if (!array_key_exists($name, $values)) {
                continue;
            }
            $cols[] = '`' . $column . '`';
            $args[] = $values[$name];
            if ('failures' === $name && ($keepFailures || $stopped)) {
                continue;
            }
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
        $st = self::$DB->link()->prepare($sql);
        return $st->execute(array_merge($args, $updArgs)) ? $st->rowCount() : false;
    }
    /**
     * Seconds that a node on the image store of its master waits for the check
     * of the master, before it reads the files itself: after a capture or a
     * repair, and for the schedule, which reads every image.
     *
     * @var int
     */
    const MASTER_WAIT = 21600;
    const MASTER_WAIT_SCHEDULED = 86400;
    /**
     * What a node that is attached to the image store of its master does about
     * its own check (#4248, ADR 0076). It says nothing about the files: before
     * 'take', the caller proves that the two folders are one.
     *
     * @param int $imageID    The image.
     * @param int $nodeID     The node.
     * @param int $masterID   Its master.
     * @param int $generation The image's generation now.
     *
     * @return string 'own' for a check of its own, 'wait' when the master has to
     *                check first, 'take' for the result of the master
     */
    public function masterCheck(int $imageID, int $nodeID, int $masterID, int $generation): string
    {
        $st = self::$DB->link()->prepare(
            'SELECT `m`.`ivState` = ? AND `m`.`ivGeneration` = ? AND `m`.`ivRequested` <> ?'
            . ' AND `m`.`ivReadAt` IS NOT NULL AS `isDone`,'
            // A result of this version and a scheduled check is no open check.
            . ' `m`.`ivRequested` <> 0 AND NOT (`m`.`ivRequested` = ? AND `m`.`ivGeneration` = ?)'
            // A transfer that stops again and again renews the request each
            // time, but not the start of the repair (markRepairing()).
            . ' AND IFNULL(IFNULL(`m`.`ivRepairAt`, `m`.`ivRequestedAt`) > NOW() - INTERVAL ? SECOND, 0) AS `isOpen`,'
            . ' IFNULL(`m`.`ivLastAttempt` > NOW() - INTERVAL ? SECOND, 0) AS `isAlive`,'
            . ' IFNULL(`n`.`ivRequested`, 0) AS `flag`,'
            . ' IFNULL(`n`.`ivState` = ? AND `n`.`ivGeneration` = ? AND `n`.`ivReadAt` >= `m`.`ivReadAt`, 0) AS `isTaken`,'
            . ' IFNULL(`n`.`ivRequestedAt` > NOW() - INTERVAL ? SECOND, 0) AS `isSoon`'
            . ' FROM `imageVerifications` AS `m` LEFT JOIN `imageVerifications` AS `n`'
            . ' ON `n`.`ivImageID` = `m`.`ivImageID` AND `n`.`ivNodeID` = ?'
            . ' WHERE `m`.`ivImageID` = ? AND `m`.`ivNodeID` = ?'
        );
        $st->execute([
            ImageIntegrity::VERIFIED, $generation, ImageIntegrity::DUE,
            ImageIntegrity::SCHEDULED, $generation, self::MASTER_WAIT,
            self::MASTER_WAIT_SCHEDULED + ((int)self::getSetting('IMAGEVERIFYSLEEPTIME') ?: 3600),
            ImageIntegrity::VERIFIED, $generation,
            self::MASTER_WAIT_SCHEDULED,
            $nodeID, $imageID, $masterID
        ]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        // A person who asks for a check of this node gets one.
        if (!is_array($row) || ImageIntegrity::REQUESTED === (int)$row['flag']) {
            return 'own';
        }
        if (!(int)$row['isDone']) {
            return (int)$row['isOpen'] ? 'wait' : 'own';
        }
        // Each pass of the master writes the time of its check. Without a new
        // one, nobody looks at the files, and its Verified says nothing.
        if (!(int)$row['isAlive']) {
            return 'own';
        }
        // The schedule wants a new read, and this node has the last one. The
        // times of the two requests are not compared: each machine writes its
        // own, and the read of the master can come before the request here.
        if (ImageIntegrity::SCHEDULED === (int)$row['flag'] && (int)$row['isTaken']) {
            return (int)$row['isSoon'] ? 'wait' : 'own';
        }
        return 'take';
    }
    /**
     * Whether a node has the Verified result of its master, or a newer one of
     * its own, and the master is still confirmed (FOGService::copyConfirmed()).
     *
     * @param int $imageID    The image.
     * @param int $nodeID     The node.
     * @param int $masterID   Its master.
     * @param int $generation The image's generation.
     *
     * @return bool
     */
    public function hasResultOf(int $imageID, int $nodeID, int $masterID, int $generation): bool
    {
        $node = $this->currentRow($imageID, $nodeID);
        $master = $this->currentRow($imageID, $masterID);
        foreach ([$node, $master] as $row) {
            if (null === $row || ImageIntegrity::VERIFIED !== $row['state'] || $generation !== $row['generation'] || null === $row['readAt']) {
                return false;
            }
        }
        return ImageIntegrity::DUE !== $master['requested'] && $node['readAt'] >= $master['readAt'];
    }
    /**
     * Gives a node the Verified result of the master whose files it uses
     * (#4248, ADR 0076), with the time at which the master read them.
     *
     * The checks and the write are one transaction. It holds the generation of
     * the image and the rows of both nodes, so another writer comes before the
     * checks, which then see it, or after the write, and then its result stays.
     *
     * @param int    $imageID    The image.
     * @param int    $nodeID     The node that takes the result.
     * @param int    $masterID   Its master. The caller checks that it is that.
     * @param int    $generation The generation that the node looked at.
     * @param int    $duration   The seconds that the pull took.
     * @param string $since      Y-m-d H:i:s on the database clock, from before
     *                           the proof of one folder. A repair mark since
     *                           then stays, as in record().
     *
     * @throws \Throwable When the write failed, also for a deadlock or a lock
     *                    wait that is too long. Then nothing is written.
     *
     * @return int|false The rows the write changed, 0 when there is nothing to
     *                   take. 0 on a storage node, which hands the work to the
     *                   main server; false when that did not accept it.
     */
    public function takeVerified(int $imageID, int $nodeID, int $masterID, int $generation, int $duration, string $since)
    {
        // Without locks first: each pass asks this for every image, and a
        // storage node would send each one to the main server.
        if (null === $this->_verifiedToTake($imageID, $nodeID, $masterID, $generation, $since, false)) {
            return 0;
        }
        if (!NodeWrites::route(
            [
                'op' => 'verify',
                'kind' => 'inherit',
                'image' => $imageID,
                'node' => $nodeID,
                'master' => $masterID,
                'generation' => $generation,
                'duration' => $duration,
                'since' => $since
            ],
            $answer
        )) {
            return NodeWrites::accepted($answer) ? 0 : false;
        }
        return self::$DB->transaction(function () use ($imageID, $nodeID, $masterID, $generation, $duration, $since): int {
            $taken = $this->_verifiedToTake($imageID, $nodeID, $masterID, $generation, $since, true);
            if (null === $taken) {
                return 0;
            }
            if (!$taken['hasRow']) {
                // A lock on a row that is not there stops no insert when the
                // server runs READ COMMITTED. This fails if one came first.
                self::$DB->link()->prepare(
                    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`) VALUES (?, ?)'
                )->execute([$imageID, $nodeID]);
            }
            $wrote = $this->record($imageID, $nodeID, ImagePull::verifiedValues($generation, 0, $duration, $taken['readAt']));
            if (false === $wrote) {
                throw new \RuntimeException('the row was not written');
            }
            return $wrote;
        });
    }
    /**
     * What takeVerified() writes, or null when there is nothing to take: the
     * image has another generation, the master is not confirmed
     * (FOGService::copyConfirmed()) or its read time is not known, the node is
     * confirmed already with a read that is not older, a check found problems
     * in it, or it has a repair mark since $since.
     *
     * @param int    $imageID    The image.
     * @param int    $nodeID     The node.
     * @param int    $masterID   Its master.
     * @param int    $generation The generation.
     * @param string $since      See takeVerified().
     * @param bool   $lock       Hold what was read until the transaction ends.
     *
     * @return array|null readAt, and hasRow: whether the node has a row
     */
    private function _verifiedToTake(int $imageID, int $nodeID, int $masterID, int $generation, string $since, bool $lock): ?array
    {
        $db = self::$DB->link();
        // Shared is enough to keep the generation, and the writers of the rows
        // below share this lock. An image that is deleted is locked first too.
        $st = $db->prepare('SELECT `imageGeneration` FROM `images` WHERE `imageID` = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $st->execute([$imageID]);
        $now = $st->fetchColumn();
        $st->closeCursor();
        if (false === $now || (int)$now !== $generation) {
            return null;
        }
        // The index gives the order of the locks. A view has none.
        $st = $db->prepare(
            'SELECT `ivNodeID`, `ivReadAt`, `ivGeneration` = ? AND `ivState` = ? AND `ivRequested` <> ? AS `isConfirmed`,'
            . ' IFNULL(' . self::problemsSql('?') . ', 0) AS `hasProblems`,'
            . ' `ivRepairAt` IS NOT NULL AND ' . self::LAST_MARK_SQL . ' >= ? AS `isMarked`'
            . ' FROM `imageVerifications`' . ($lock ? ' FORCE INDEX (`ivImageNode`)' : '')
            . ' WHERE `ivImageID` = ? AND `ivNodeID` IN (?, ?) ORDER BY `ivNodeID`' . ($lock ? ' FOR UPDATE' : '')
        );
        $st->execute([$generation, ImageIntegrity::VERIFIED, ImageIntegrity::DUE, $generation, $since, $imageID, $nodeID, $masterID]);
        // Not fetchAll(): the link is unbuffered, and a lock that does not come
        // for the second row would only end the list there. fetch() throws.
        $rows = [];
        while ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
            $rows[(int)$row['ivNodeID']] = $row;
        }
        $st->closeCursor();
        $master = $rows[$masterID] ?? null;
        $node = $rows[$nodeID] ?? null;
        if (null === $master || !(int)$master['isConfirmed'] || null === $master['ivReadAt']
            || (null !== $node && (
                ((int)$node['isConfirmed'] && (string)$node['ivReadAt'] >= (string)$master['ivReadAt'])
                || (int)$node['hasProblems'] || (int)$node['isMarked']
            ))
        ) {
            return null;
        }
        return ['readAt' => (string)$master['ivReadAt'], 'hasRow' => null !== $node];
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
            . ' AND `ivRepairAt` IS NOT NULL AND ' . self::LAST_MARK_SQL . ' >= ?'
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
     * Whether the verifier has work for the copy a WIM task would use.
     *
     * Capture checkout marks the copy due after saving the new generation.
     * markDue() retains the previous result, including its generation. The
     * verifier serves an open flag by reading the files on disk, and it
     * records the result at the image's current generation. So an open flag
     * on a row whose generation is below the image's is work for the current
     * copy. A terminal result for the current generation takes precedence
     * over an open flag.
     *
     * The test uses the generation, not a time. imageLastDeploy is not the
     * capture time: every deploy completion writes it too. Also, ivRequestedAt
     * is the database clock and imageLastDeploy is the PHP clock, which can
     * be in different time zones.
     *
     * @param int      $imageID    The image.
     * @param int      $nodeID     The selected storage node.
     * @param int      $generation The image generation the boot saw.
     * @param callable $rows       The database reader used by the boot guard.
     *
     * @return bool
     */
    public static function hasOpenRequestForCopy(
        int $imageID,
        int $nodeID,
        int $generation,
        callable $rows
    ): bool {
        if ((int)self::getSetting('IMAGEVERIFYGLOBALENABLED') < 1) {
            return false;
        }
        // Same full-pass interval and default as ImageVerify::_serveRequests().
        $dueSeconds = (int)self::getSetting('IMAGEVERIFYSLEEPTIME') ?: 3600;
        return [] !== $rows(
            'SELECT `ivID` FROM `imageVerifications` JOIN `images` ON `imageID` = `ivImageID`'
            . ' WHERE `ivImageID` = :image AND `ivNodeID` = :node AND `imageGeneration` = :gen'
            . ' AND ' . self::_openFlagSql($dueSeconds)
            . ' AND ((`ivGeneration` = `imageGeneration` AND `ivState` IN (:pending, :notVerified))'
            . ' OR `ivGeneration` < `imageGeneration`)',
            [
                ':image' => $imageID,
                ':node' => $nodeID,
                ':gen' => $generation,
                ':pending' => ImageIntegrity::PENDING,
                ':notVerified' => ImageIntegrity::NOT_VERIFIED,
            ]
        );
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
     * Marks an image due for a check on a node: a capture landed there, or
     * the replicator recopied a file of it there while Image Verify is off
     * (#2429). While Image Verify is on, the replicator uses markRepairing().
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
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server.
     */
    public function markDue($imageID, $nodeID)
    {
        if (!NodeWrites::route(
            ['op' => 'verify', 'kind' => 'due', 'image' => (int)$imageID, 'node' => (int)$nodeID]
        )) {
            return 0;
        }
        $req = ImageIntegrity::REQUESTED;
        $sched = ImageIntegrity::SCHEDULED;
        $due = ImageIntegrity::DUE;
        $st = self::$DB->link()->prepare(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`, `ivRequested`, `ivRequestedAt`)'
            . ' VALUES (?, ?, ' . $due . ', NOW())'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `ivRequestedAt` = NOW(),'
            . ' `ivRequested` = IF(`ivRequested` IN (' . $req . ', ' . $sched
            . '), `ivRequested`, ' . $due . ')'
        );
        return $st->execute([(int)$imageID, (int)$nodeID]) ? $st->rowCount() : false;
    }
    /**
     * Marks a target copy as Pending, before the replicator deletes or
     * recopies a file of it there (#2429, #4321).
     *
     * markDue() keeps the row's state, so a Verified copy stayed eligible
     * under Require Verified while a file of it was gone. This state is
     * Pending, which Require Verified refuses. One statement:
     *  - ivState is Pending;
     *  - ivRequested rises to DUE, and never lowers a REQUESTED or a
     *    SCHEDULED (the same IF as markDue());
     *  - ivRepairAt is now: the repair window opens (ImageVerify::serveImage()
     *    records only a Verified result in it);
     *  - ivRepairAttempts: a mark on a copy that had VERIFIED at the image's
     *    current generation (ivLastSuccessGeneration), or that a full pass
     *    has recorded FAILED at it, is a REPAIR and counts one more attempt.
     *    Any other mark is the DISTRIBUTION of a capture: no row, a row of
     *    an older generation, or a copy that was marked at this generation
     *    but has no result at it yet (a transfer that stopped part way and
     *    is copied again). The count is 0 and the row takes the image's
     *    generation. The window still opens for a distribution, so a pass
     *    that reads a half-copied file records no false Failed. A
     *    distribution that already has a window at this generation keeps
     *    it, so the window closes and a Failed result can be recorded;
     *    after that the next mark is a repair, and the cap bounds them.
     *
     * The list of failures stays, so a Failed copy is still no source for the
     * replicator (sourceFailed()). A mark at a new generation clears it: it
     * describes the old capture.
     *
     * With $ended false the last copy was interrupted: the replicator
     * restarted, FOG stopped lftp, or the node went away (#4439).
     * A mark on an open repair (isOpenRepair()) then continues the same
     * attempt. The count and the window stay, and the answer is false, so
     * there is no second "repair started" audit row. A mark on any other row
     * counts, whatever $ended says. A copy that ends by itself is $ended
     * true, also with an error or a crash, so the limit needs no result of
     * Image Verify. Only a node that goes away during every copy is not
     * bounded here: the replicator log shows it offline each time.
     *
     * With $count false (IMAGEVERIFYREPAIR off) no limit of attempts applies.
     * The mark is never a repair: ivRepairAttempts is 0, and a window at the
     * image's generation always stays. A window that moved on each cycle
     * would never close, and a transfer that always stops would show Pending
     * for good and never Failed.
     *
     * The count is decided inside the one upsert, so it is atomic. The kind
     * of mark that is returned comes from a read just before it. A race
     * between the two can only change which audit row the caller writes,
     * never the count. (A user variable set inside the statement would make
     * the read atomic too, but MySQL 8.0 deprecates that.)
     *
     * @param int      $imageID    The image.
     * @param int      $nodeID     The storage node.
     * @param int|null $generation The image's generation now; null leaves the
     *                             row's generation as it is and counts an
     *                             attempt on an existing row (a new row
     *                             starts at 0).
     * @param bool     $count      False counts no attempt.
     * @param bool     $ended      False when the last copy did not end by
     *                             itself. It needs a generation.
     *
     * @return bool True for a repair (an attempt was counted), false for the
     *              distribution of a new capture, for an open repair that
     *              goes on, and for $count false
     */
    public function markRepairing(
        $imageID,
        $nodeID,
        $generation = null,
        $count = true,
        $ended = true
    ) {
        // The main server decides the kind of mark and answers it.
        if (!NodeWrites::route(
            [
                'op' => 'verify',
                'kind' => 'repairing',
                'image' => (int)$imageID,
                'node' => (int)$nodeID,
                'generation' => null === $generation ? null : (int)$generation,
                'count' => (bool)$count,
                'ended' => (bool)$ended,
            ],
            $result
        )) {
            return $count && NodeWrites::accepted($result) && !empty($result['repair']);
        }
        $link = self::$DB->link();
        $req = ImageIntegrity::REQUESTED;
        $sched = ImageIntegrity::SCHEDULED;
        $due = ImageIntegrity::DUE;
        $args = [(int)$imageID, (int)$nodeID];
        $genCol = '';
        $genVal = '';
        // ivLastSuccessGeneration is NOT NULL DEFAULT 0, so a copy that never
        // verified also reads 0. "Verified at this generation" therefore
        // needs a recorded success (ivLastSuccess) as well, or every mark on
        // a generation 0 image would count as a repair.
        $st = $link->prepare(
            'SELECT `ivLastSuccessGeneration`, `ivLastSuccess`, `ivState`,'
            . ' `ivGeneration`, `ivRepairAt`'
            . ' FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
        );
        $st->execute([(int)$imageID, (int)$nodeID]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        // The link is unbuffered: drain the statement before the next one.
        $st->closeCursor();
        // Without a generation every mark on an existing row is a repair;
        // the insert path makes a row with no attempt.
        $repair = false !== $row;
        $attempts = ' `ivRepairAttempts` = `ivRepairAttempts` + 1,';
        // Every mark opens the window (the clock of serveImage()'s rule)...
        $window = ' `ivRepairAt` = NOW(),';
        if (null !== $generation) {
            // A REPAIR: the copy verified at this generation, or a full pass
            // recorded it Failed at this generation (a distribution whose
            // window closed on a bad copy: the next mark is an attempt, or
            // a transfer that always stops part way would loop Pending,
            // Failed, Pending and never reach the cap). The window and the
            // count are assigned before ivState and ivGeneration in the
            // UPDATE, so this reads the row's own values.
            $isRepair = '((`ivLastSuccess` IS NOT NULL'
                . ' AND `ivLastSuccessGeneration` = ?)'
                . ' OR (`ivState` = \'' . ImageIntegrity::FAILED . '\''
                . ' AND `ivGeneration` = ?))';
            // An open repair whose copy was interrupted is no new attempt
            // (#4439). The mark then falls to the two rules below for a mark
            // that is no repair: it keeps the window and the count.
            if (!$ended) {
                $isRepair = '(' . $isRepair
                    . ' AND NOT ' . self::_openRepairSql() . ')';
            }
            // ...except a distribution that already has a window at this
            // generation keeps it. A transfer that stops part way on every
            // cycle would otherwise move the window every 10 minutes, and it
            // would never close: the copy would stay Pending for good and
            // never show Failed. A repair attempt opens a new window; the
            // cap bounds those.
            $window = ' `ivRepairAt` = IF(' . $isRepair . ', NOW(),'
                . ' IF(`ivRepairAt` IS NOT NULL AND `ivGeneration` = ?,'
                . ' `ivRepairAt`, NOW())),';
            // A repair counts one more attempt; a distribution starts at 0
            // and stores this generation.
            $repair = false !== $row && (
                (null !== $row['ivLastSuccess']
                    && (int)$row['ivLastSuccessGeneration'] === (int)$generation)
                || (ImageIntegrity::FAILED === $row['ivState']
                    && (int)$row['ivGeneration'] === (int)$generation)
            );
            if (!$ended && $repair) {
                $repair = !self::isOpenRepair(
                    $row['ivState'],
                    $row['ivRepairAt'],
                    $row['ivGeneration'],
                    $generation
                );
            }
            $genCol = ' `ivGeneration`,';
            $genVal = ' ?,';
            // A mark that is not a repair keeps the count at the same
            // generation: the second mark inside a repair's window finds the
            // row Pending, and a reset there would hold the count at 0 or 1
            // for good. A new generation starts at 0.
            $attempts = ' `ivRepairAttempts` = IF(' . $isRepair
                . ', `ivRepairAttempts` + 1,'
                . ' IF(`ivGeneration` = ?, `ivRepairAttempts`, 0)),';
            if (!$count) {
                $window = ' `ivRepairAt` = IF(`ivRepairAt` IS NOT NULL'
                    . ' AND `ivGeneration` = ?, `ivRepairAt`, NOW()),';
                $attempts = ' `ivRepairAttempts` = 0,';
            }
            // Before ivGeneration is assigned, so this reads the row's own.
            $window .= ' `ivFailures` = IF(`ivGeneration` = ?, `ivFailures`, NULL),'
                . ' `ivGeneration` = ?,';
            // Every placeholder after id and node is the generation: one in
            // VALUES, then each one in the UPDATE. Counted from the SQL, so
            // an edit to a fragment cannot leave the list out of step.
            $args = array_merge(
                $args,
                array_fill(
                    0,
                    1 + substr_count($attempts . $window, '?'),
                    (int)$generation
                )
            );
        } elseif (!$count) {
            $window = ' `ivRepairAt` = IFNULL(`ivRepairAt`, NOW()),';
            $attempts = ' `ivRepairAttempts` = 0,';
        }
        // The count comes before the window. It reads ivRepairAt, and the
        // server runs the assignments from left to right.
        $link->prepare(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`,' . $genCol . ' `ivState`,'
            . ' `ivRequested`, `ivRequestedAt`, `ivRepairAt`,'
            . ' `ivRepairAttempts`)'
            . ' VALUES (?, ?,' . $genVal . ' \'' . ImageIntegrity::PENDING
            . '\', ' . $due . ', NOW(), NOW(), 0)'
            . ' ON DUPLICATE KEY UPDATE'
            . $attempts
            . $window
            . ' `ivState` = \'' . ImageIntegrity::PENDING . '\','
            . ' `ivRequestedAt` = NOW(),'
            . ' `ivRequested` = IF(`ivRequested` IN (' . $req . ', ' . $sched
            . '), `ivRequested`, ' . $due . ')'
        )->execute($args);
        return $count && $repair;
    }
    /**
     * Records that FOG does not copy an image to a node, and why (#3834).
     *
     * The image page shows it as it shows a pull that failed
     * (ImagePullNodeSource): Failed, with the reason and no problem.
     *
     * A copy that is right keeps its row: it waits for nothing, and a Failed
     * row can stop the deploys from the node. So does a copy that a check
     * found bad: without that result, it could be the source of good copies
     * later. Its reason goes to imageCopyWaits, and shows beside the result
     * (#4338). The write asks this too, so a check that ends after the read
     * here is not lost. A row that says this already stays: each pass asks
     * again.
     *
     * All of it is asked on the main server too: it does not take the word of
     * a storage node. The generation and the path of the text are those of the
     * image, for the same reason.
     *
     * A refusal that stops a running repair copy gives its attempt back, once
     * (#4446): the count goes down by one, and the row goes to Failed when it
     * has problems, else to Not Verified. So the repair is no longer open. That
     * happens here, not when the refusal ends: it can last days, and a full
     * pass records Failed meanwhile.
     *
     * @param int    $imageID The image.
     * @param int    $nodeID  The storage node that gets no files.
     * @param string $reason  Why, as a code of Image::refusalText(). Every
     *                        viewer of the image reads its text.
     * @param bool   $ended   False when FOG stops a running copy to the node
     *                        now.
     *
     * @throws \InvalidArgumentException For a code that FOG does not know.
     *
     * @return int|false The rows the write changed; false when it failed.
     *                   0 when nothing is to be written, and on a storage
     *                   node, which hands the write to the main server. For
     *                   a copy with problems, the answer of
     *                   ImageCopyWaitManager::store().
     */
    public function markRefused(int $imageID, int $nodeID, string $reason, bool $ended = true)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `imagePath`, IFNULL(' . self::_keepsSql('`imageGeneration`') . ', 0), `imageGeneration`,'
            . ' IFNULL(' . self::problemsSql('`imageGeneration`') . ', 0),'
            . ' IFNULL(' . self::_openRepairSql('`imageGeneration`') . ', 0),'
            . ' `ivGeneration`, `ivState`, `ivFailures`, `ivMessage` FROM `images`'
            . ' LEFT JOIN `imageVerifications` ON `ivImageID` = `imageID` AND `ivNodeID` = ? WHERE `imageID` = ?'
        );
        $st->execute([$nodeID, $imageID]);
        $row = $st->fetch(\PDO::FETCH_NUM);
        $st->closeCursor();
        if (!$row) {
            return 0;
        }
        $message = Image::refusalText($reason, (string)$row[0]);
        if (null === $message) {
            throw new \InvalidArgumentException(sprintf('Unknown reason: %s', $reason));
        }
        // Before every branch below: each of them can leave the row as it is.
        // A storage node sends this only while there is an attempt to give
        // back, and the main server then does the rest of this method too.
        if (!$ended && (int)$row[4]) {
            if (!NodeWrites::route(
                ['op' => 'verify', 'kind' => 'refused', 'image' => $imageID, 'node' => $nodeID, 'reason' => $reason, 'ended' => false]
            )) {
                return 0;
            }
            // The new state ends the open repair, so a second call changes
            // nothing. ivRepairAt stays: record() needs it to refuse the
            // Verified result of a pass that began before the mark.
            // ivState is assigned last, so the problems test reads the old one.
            $generation = '(SELECT `imageGeneration` FROM `images` WHERE `imageID` = `ivImageID`)';
            self::$DB->link()->prepare(
                'UPDATE `imageVerifications` SET `ivRepairAttempts` = GREATEST(`ivRepairAttempts`, 1) - 1,'
                . ' `ivState` = IF(' . self::problemsSql($generation) . ', ?, ?)'
                . ' WHERE `ivImageID` = ? AND `ivNodeID` = ? AND ' . self::_openRepairSql($generation)
            )->execute([ImageIntegrity::FAILED, ImageIntegrity::NOT_VERIFIED, $imageID, $nodeID]);
            // Again, on the row as it is now: a half copied one is not
            // confirmed any more.
            return $this->markRefused($imageID, $nodeID, $reason);
        }
        if ((int)$row[3]) {
            return (new ImageCopyWaitManager())->store($imageID, $nodeID, $reason);
        }
        $message = mb_substr($message, 0, 1000);
        if ((int)$row[1]
            || [(string)$row[2], ImageIntegrity::FAILED, self::REFUSED, $message] === array_map('strval', array_slice($row, 5))
            || !NodeWrites::route(
                ['op' => 'verify', 'kind' => 'refused', 'image' => $imageID, 'node' => $nodeID, 'reason' => $reason]
            )
        ) {
            return 0;
        }
        // The server assigns from left to right, and each condition reads the
        // columns as they are by then. So the columns of the condition come
        // last, the generation after the others: with the new values before
        // it, the condition still says no. A new generation starts the repair
        // count and window over, as in record().
        $keeps = self::_keepsSql('VALUES(`ivGeneration`)');
        $set = [];
        foreach (['ivRepairAttempts' => '0', 'ivRepairAt' => 'NULL'] as $column => $none) {
            $set[] = "`$column` = IF($keeps OR `ivGeneration` = VALUES(`ivGeneration`), `$column`, $none)";
        }
        foreach (['ivLastAttempt', 'ivMessage', 'ivFailures', 'ivState', 'ivGeneration'] as $column) {
            $set[] = "`$column` = IF($keeps, `$column`, VALUES(`$column`))";
        }
        $st = self::$DB->link()->prepare(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`, `ivLastAttempt`, `ivMessage`, `ivFailures`, `ivState`, `ivGeneration`)'
            . ' SELECT `imageID`, ?, ?, ?, ?, ?, `imageGeneration` FROM `images` WHERE `imageID` = ?'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $set)
        );
        return $st->execute([$nodeID, self::storageNow(), $message, self::REFUSED, ImageIntegrity::FAILED, $imageID])
            ? $st->rowCount()
            : false;
    }
    /**
     * The test of a row that markRefused() leaves alone: the copy is confirmed,
     * as copyConfirmed() of FOGService says it for a target, or a check found
     * problems in it and no check has passed since (sourceFailed()). Both at
     * the image's generation. With another state, clearRefused() would forget
     * those problems, and the bad copy could be a source again.
     *
     * @param string $generation SQL for the image's generation.
     *
     * @return string
     */
    private static function _keepsSql(string $generation): string
    {
        $due = '`ivRequested` = ' . ImageIntegrity::DUE;
        return '(`ivGeneration` = ' . $generation . ' AND ('
            . "(`ivState` = '" . ImageIntegrity::VERIFIED . "' AND NOT $due)"
            . ' OR (`ivLastSuccessGeneration` = ' . $generation . ' AND ('
            . "(`ivState` = '" . ImageIntegrity::PENDING . "' AND `ivRequested` = " . ImageIntegrity::REQUESTED . ')'
            . " OR (`ivState` = '" . ImageIntegrity::UNAVAILABLE . "' AND NOT $due)))"
            . ' OR ' . self::problemsSql($generation) . '))';
    }
    /**
     * The test of a row with the problems of a check at the image's
     * generation, and no check has passed since.
     *
     * @param string $generation SQL for the image's generation.
     *
     * @return string SQL, in parentheses; NULL when there is no row
     */
    public static function problemsSql(string $generation): string
    {
        return '(`ivGeneration` = ' . $generation . " AND `ivState` <> '" . ImageIntegrity::VERIFIED . "'"
            . " AND IFNULL(`ivFailures`, '" . self::REFUSED . "') NOT IN ('" . self::REFUSED . "', '" . self::STOPPED . "'))";
    }
    /**
     * Has a check found problems in the copy of an image on a node
     * (problemsSql())? Unlike sourceFailed(), a pull that only stopped and a
     * refusal do not count.
     *
     * @param int $imageID    The image.
     * @param int $nodeID     The storage node.
     * @param int $generation The image's generation now.
     *
     * @return bool
     */
    public function hasProblems(int $imageID, int $nodeID, int $generation): bool
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageVerifications` WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND ' . self::problemsSql('?')
        );
        $st->execute([$imageID, $nodeID, $generation]);
        $found = $st->fetchColumn();
        $st->closeCursor();
        return false !== $found;
    }
    /**
     * Is the row of an image on a node that of markRefused()?
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return bool
     */
    public function isRefused(int $imageID, int $nodeID): bool
    {
        $st = self::$DB->link()->prepare(
            'SELECT 1 FROM `imageVerifications` WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivState` = ? AND `ivFailures` = ?'
        );
        $st->execute([$imageID, $nodeID, ImageIntegrity::FAILED, self::REFUSED]);
        $found = $st->fetchColumn();
        $st->closeCursor();
        return false !== $found;
    }
    /**
     * Takes back markRefused(), when nothing stops the copy any more.
     *
     * Without this, the old reason stays until a check has read the copy, and
     * the next copy counts as the repair of a bad one (markRepairing()). The
     * refusal replaced what the last check said, so a check is due. A refusal
     * beside the problems of a check (imageCopyWaits) replaced nothing: only
     * its reason goes.
     *
     * @param int       $imageID   The image.
     * @param int       $nodeID    The storage node.
     * @param bool|null $isRefused The answer of isRefused(), when the caller
     *                             has it; null reads it.
     *
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server.
     */
    public function clearRefused(int $imageID, int $nodeID, ?bool $isRefused = null)
    {
        // Read first: the replicator asks this for every image and node of a
        // pass, and a storage node would send each one to the main server.
        $waits = new ImageCopyWaitManager();
        $isRefused = $isRefused ?? $this->isRefused($imageID, $nodeID);
        $hasRefusal = $waits->hasRefusal($imageID, $nodeID);
        if ((!$isRefused && !$hasRefusal)
            || !NodeWrites::route(['op' => 'verify', 'kind' => 'unrefused', 'image' => $imageID, 'node' => $nodeID])
        ) {
            return 0;
        }
        $cleared = $hasRefusal ? $waits->clear($imageID, $nodeID) : 0;
        if (!$isRefused) {
            return $cleared;
        }
        $st = self::$DB->link()->prepare(
            'UPDATE `imageVerifications` SET `ivState` = ?, `ivMessage` = \'\', `ivFailures` = NULL'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ? AND `ivState` = ? AND `ivFailures` = ?'
        );
        $done = $st->execute([ImageIntegrity::NOT_VERIFIED, $imageID, $nodeID, ImageIntegrity::FAILED, self::REFUSED]);
        return $done ? $this->markDue($imageID, $nodeID) : false;
    }
    /**
     * Is the repair of a copy open: marked, and with no result yet (#4439)?
     *
     * ivRepairAt must be set. A Verified result clears it, and so does a
     * Failed one after the window. Without it a Pending row is a request for
     * a check, and an Unavailable row is a copy that no repair is running on.
     * A refusal that stops an open repair gives its attempt back and ends it
     * with another state (markRefused()). ivRepairAt stays.
     * _openRepairSql() is the same rule for a statement.
     *
     * @param string      $state         The row's ivState.
     * @param string|null $repairAt      The row's ivRepairAt.
     * @param int         $rowGeneration The row's ivGeneration.
     * @param int         $generation    The image's generation now.
     *
     * @return bool
     */
    public static function isOpenRepair($state, $repairAt, $rowGeneration, $generation)
    {
        return in_array($state, self::OPEN_REPAIR_STATES, true)
            && null !== $repairAt
            && (int)$rowGeneration === (int)$generation;
    }
    /**
     * Is a repair of this copy open now? isOpenRepair() on its row.
     *
     * @param int $imageID    The image.
     * @param int $nodeID     The storage node.
     * @param int $generation The image's generation now.
     *
     * @return bool false when there is no row
     */
    public function isRepairOpen(int $imageID, int $nodeID, int $generation): bool
    {
        $row = $this->currentRow($imageID, $nodeID);
        return null !== $row
            && self::isOpenRepair($row['state'], $row['repairAt'], $row['generation'], $generation);
    }
    /**
     * The rule of isOpenRepair() as SQL.
     *
     * @param string $generation SQL for the image's generation now.
     *
     * @return string
     */
    private static function _openRepairSql(string $generation = '?')
    {
        return '(`ivState` IN (\'' . implode('\', \'', self::OPEN_REPAIR_STATES) . '\')'
            . ' AND `ivRepairAt` IS NOT NULL AND `ivGeneration` = ' . $generation . ')';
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
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server.
     */
    public function demoteScheduled($imageID, $nodeID)
    {
        if (!NodeWrites::route(
            ['op' => 'verify', 'kind' => 'demote', 'image' => (int)$imageID, 'node' => (int)$nodeID]
        )) {
            return 0;
        }
        $st = self::$DB->link()->prepare(
            'UPDATE `imageVerifications`'
            . ' SET `ivRequested` = ' . ImageIntegrity::DUE
            . ', `ivRequestedAt` = NOW()'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND `ivRequested` = ' . ImageIntegrity::SCHEDULED
        );
        return $st->execute([(int)$imageID, (int)$nodeID]) ? $st->rowCount() : false;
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
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server.
     */
    public function markScheduled(array $nodeIDs)
    {
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        if (!$nodeIDs) {
            return 0;
        }
        if (!NodeWrites::route(['op' => 'verify', 'kind' => 'scheduled', 'nodeIDs' => $nodeIDs])) {
            return 0;
        }
        $req = ImageIntegrity::REQUESTED;
        $sched = ImageIntegrity::SCHEDULED;
        // The ids are cast to int above, so they are safe to write inline.
        return self::$DB->link()->exec(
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
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server.
     */
    public function clearRequested($imageID, $nodeID, $passStart)
    {
        if (!NodeWrites::route(
            [
                'op' => 'verify',
                'kind' => 'clearRequested',
                'image' => (int)$imageID,
                'node' => (int)$nodeID,
                'passStart' => (string)$passStart,
            ]
        )) {
            return 0;
        }
        $st = self::$DB->link()->prepare(
            'UPDATE `imageVerifications` SET `ivRequested` = 0'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
            . ' AND (`ivRequestedAt` IS NULL OR `ivRequestedAt` < ?)'
        );
        return $st->execute([(int)$imageID, (int)$nodeID, (string)$passStart]) ? $st->rowCount() : false;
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
