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
        $st = self::$DB->link()->prepare(
            'SELECT `ivRequested` FROM `imageVerifications`'
            . ' WHERE `ivImageID` = ? AND `ivNodeID` = ?'
        );
        $st->execute([(int)$imageID, (int)$nodeID]);
        return 1 === (int)$st->fetchColumn();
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
     * Is any verify request open, on any node?
     *
     * @return bool
     */
    public function anyRequested()
    {
        return false !== self::$DB->link()->query(
            'SELECT 1 FROM `imageVerifications` WHERE `ivRequested` = 1 LIMIT 1'
        )->fetchColumn();
    }
    /**
     * The images with a verify request on one node.
     *
     * @param int $nodeID The storage node.
     *
     * @return array The image ids.
     */
    public function requestedImageIDs($nodeID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ivImageID` FROM `imageVerifications`'
            . ' WHERE `ivNodeID` = ? AND `ivRequested` = 1'
        );
        $st->execute([(int)$nodeID]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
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
