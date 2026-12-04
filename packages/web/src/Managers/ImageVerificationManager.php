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
     * Writes the result for one image on one node, creating the row if needed.
     *
     * Only the keys in $values are written. A null value writes SQL NULL
     * (ivLastAttempt, ivLastSuccess and ivFailures take it).
     *
     * @param int   $imageID The image.
     * @param int   $nodeID  The storage node.
     * @param array $values  friendly name (see COLUMNS) => value
     *
     * @return void
     */
    public function record($imageID, $nodeID, array $values)
    {
        $cols = ['`ivImageID`', '`ivNodeID`'];
        $args = [(int)$imageID, (int)$nodeID];
        $upd = [];
        foreach (self::COLUMNS as $name => $column) {
            if (!array_key_exists($name, $values)) {
                continue;
            }
            $cols[] = '`' . $column . '`';
            $args[] = $values[$name];
            $upd[] = '`' . $column . '` = VALUES(`' . $column . '`)';
        }
        $sql = 'INSERT INTO `imageVerifications` (' . implode(',', $cols) . ')'
            . ' VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        if ($upd) {
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(',', $upd);
        }
        self::$DB->link()->prepare($sql)->execute($args);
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
        return '(`ivRequested` = ' . ImageIntegrity::REQUESTED
            . ' OR (`ivRequested` = ' . ImageIntegrity::DUE
            . ' AND `ivRequestedAt` > NOW() - INTERVAL '
            . max(0, (int)$dueSeconds) . ' SECOND))';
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
     * @return array The image ids.
     */
    public function requestedImageIDs($nodeID, $dueSeconds)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ivImageID` FROM `imageVerifications`'
            . ' WHERE `ivNodeID` = ? AND ' . self::_openFlagSql($dueSeconds)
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
     * statement, so it never lowers a REQUESTED to a DUE. The time is always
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
        $due = ImageIntegrity::DUE;
        self::$DB->link()->prepare(
            'INSERT INTO `imageVerifications`'
            . ' (`ivImageID`, `ivNodeID`, `ivRequested`, `ivRequestedAt`)'
            . ' VALUES (?, ?, ' . $due . ', NOW())'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `ivRequestedAt` = NOW(),'
            . ' `ivRequested` = IF(`ivRequested` = ' . $req . ', ' . $req
            . ', ' . $due . ')'
        )->execute([(int)$imageID, (int)$nodeID]);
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
}
