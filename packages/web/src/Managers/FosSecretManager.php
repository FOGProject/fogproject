<?php
/**
 * The fosSecrets manager.
 *
 * PHP version 7.4+
 *
 * @category FosSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * The fosSecrets manager.
 *
 * @category FosSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosSecretManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'fosSecrets';
    /**
     * Every stored (sealed) value, by name.
     *
     * Only service/fossecrets.php reads this, through FosSecretsEndpoint.
     *
     * @return array name => the fsValue column
     */
    public static function sealedByName(): array
    {
        $rows = self::$DB->query(
            'SELECT `fsName`, `fsValue` FROM `fosSecrets` ORDER BY `fsName`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $out = [];
        foreach ((array)$rows as $row) {
            if (is_array($row)) {
                $out[(string)$row['fsName']] = (string)$row['fsValue'];
            }
        }
        return $out;
    }
    /**
     * The id of the secret with this name.
     *
     * @param string $name the secret name
     *
     * @return int 0 when no secret has the name
     */
    public static function idByName(string $name): int
    {
        $rows = self::$DB->query(
            'SELECT `fsID` FROM `fosSecrets` WHERE `fsName` = :name',
            [],
            [':name' => $name]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return (int)($rows[0]['fsID'] ?? 0);
    }
    /**
     * The rows the page lists. The value is not selected.
     *
     * @return array each: name, user, date
     */
    public static function listing(): array
    {
        $rows = self::$DB->query(
            'SELECT `fsName`, `fsUser`, `fsDate` FROM `fosSecrets` '
            . 'ORDER BY `fsName`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $out = [];
        foreach ((array)$rows as $row) {
            if (is_array($row)) {
                $out[] = [
                    'name' => (string)$row['fsName'],
                    'user' => (string)$row['fsUser'],
                    'date' => (string)$row['fsDate']
                ];
            }
        }
        return $out;
    }
}
