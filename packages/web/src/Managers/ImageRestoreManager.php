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

/**
 * Image restore manager class
 *
 * The collection side of the restore requests (schema step 563, #2331).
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
