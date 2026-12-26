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
     *               'state'], ints but the state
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
            . ' r.`irNewImageID`, r.`irState` FROM `imageRestore` r'
            . ' JOIN `imageArchive` a ON a.`iaImageID` = r.`irSourceImageID`'
            . ' AND a.`iaGeneration` = r.`irGeneration`'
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
                'state' => (string)$row['irState']
            ];
        }
        return $rows;
    }
    /**
     * Moves a restore from one state to another, with a message, only while
     * it is in the first.
     *
     * @param int    $id      The restore.
     * @param string $from    The state it must be in.
     * @param string $to      The state to set.
     * @param string $message The message; cut to 255 characters.
     *
     * @return bool true when the row moved
     */
    public function move($id, $from, $to, $message = '')
    {
        $st = self::$DB->link()->prepare(
            'UPDATE `imageRestore` SET `irState` = ?, `irMessage` = ?'
            . ' WHERE `irID` = ? AND `irState` = ?'
        );
        $st->execute([(string)$to, mb_substr((string)$message, 0, 255), (int)$id, (string)$from]);
        return $st->rowCount() > 0;
    }
    /**
     * Fails a restore from any state but `done` and `failed`.
     *
     * @param int    $id      The restore.
     * @param string $message The message; cut to 255 characters.
     *
     * @return void
     */
    public function fail($id, $message)
    {
        self::$DB->link()->prepare(
            "UPDATE `imageRestore` SET `irState` = 'failed', `irMessage` = ?"
            . ' WHERE `irID` = ? AND `irState` IN (' . self::openStatesSql() . ')'
        )->execute([mb_substr((string)$message, 0, 255), (int)$id]);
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
     *
     * @return void
     *
     * @throws \Throwable
     */
    public function finishPlace($id, $newImageID, $generation, array $files, $checked)
    {
        $db = self::$DB->link();
        $db->beginTransaction();
        try {
            $source = $db->prepare('SELECT `irSourceImageID`, `irGeneration` FROM `imageRestore` WHERE `irID` = ?');
            $source->execute([(int)$id]);
            $from = $source->fetch(\PDO::FETCH_NUM);
            $source->closeCursor();
            $why = false === $from ? '' : (new ImageArchiveManager())
                ->whyNotDeployable((int)$from[0], (int)$from[1], $files, 'manifest' === $checked);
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
                throw new \RuntimeException('The restore is no longer placing');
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
