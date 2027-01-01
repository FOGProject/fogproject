<?php
/**
 * Operator confirmation of Remote FOG export ownership.
 *
 * PHP version 7.4+
 *
 * @category PeerExportOrigin
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Service\NodeWrites;

/**
 * Only an unclassified record can be confirmed as local.
 *
 * @category PeerExportOrigin
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class PeerExportOrigin extends FOGBase
{
    const OBJECTS = [
        'host' => ['hosts', 'hostID', 'hostExportOrigin'],
        'group' => ['groups', 'groupID', 'groupExportOrigin'],
    ];

    /** @return bool Whether ownership is available for this object type. */
    public static function available(string $type): bool
    {
        return isset(self::OBJECTS[$type])
            && in_array(strtolower(self::OBJECTS[$type][2]), DatabaseManager::tableColumns(self::OBJECTS[$type][0]), true);
    }

    /** @return bool Whether the operator can confirm origins on this server. */
    public static function canConfirm(string $type): bool
    {
        return isset(self::OBJECTS[$type]) && !NodeWrites::active()
            && Authorization::can($type . '.edit') && self::available($type);
    }

    /** @return string The translated record origin. */
    public static function label(string $type, int $id): string
    {
        if (!self::available($type)) {
            return _('Unknown');
        }
        [$table, $key, $origin] = self::OBJECTS[$type];
        $read = self::$DB->link()->prepare("SELECT `$origin` FROM `$table` WHERE `$key` = ?");
        $read->execute([$id]);
        switch ($read->fetchColumn()) {
            case 'local':
                return _('This server');
            case 'imported':
                return _('Another server');
            default:
                return _('Unknown');
        }
    }

    /**
     * The source of a host that is bound to a Remote FOG server. A binding
     * whose pairing was deleted has no server name.
     *
     * @return array Empty for a host that is not bound, else `server` and `id`.
     */
    public static function sourceOf(int $host): array
    {
        $read = self::$DB->link()->prepare("SELECT `rsName`, `raoSourceID` FROM `remoteApplyObjects`
            JOIN `hosts` ON `hostID` = `raoLocalID` AND `hostExportOrigin` = 'imported'
            LEFT JOIN `remoteApplyPeers` ON `rapServerID` = `raoServerID`
            LEFT JOIN `remoteServers` ON `rsID` = `rapRemoteID`
            WHERE `raoType` = 'host' AND `raoLocalID` = ?");
        $read->execute([$host]);
        $row = $read->fetchAll(\PDO::FETCH_ASSOC)[0] ?? null;
        return $row ? ['server' => (string)$row['rsName'], 'id' => (int)$row['raoSourceID']] : [];
    }

    /**
     * Confirm a selection atomically, through the same SQL scope as its list.
     * Imported records cannot be relabeled. Repeated confirmation is safe.
     *
     * @return int Number of records that changed.
     */
    public static function confirm(string $type, array $ids): int
    {
        if (!self::canConfirm($type)) {
            throw new \RuntimeException(_('You do not have permission to perform this action.'), 403);
        }
        if (!$ids) {
            throw new \InvalidArgumentException(_('Select at least one record.'), 400);
        }
        foreach ($ids as $raw) {
            if ((!is_string($raw) && !is_int($raw)) || false === filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw new \InvalidArgumentException(_('Invalid record ID.'), 400);
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        [$table, $key, $origin] = self::OBJECTS[$type];
        $idColumn = "`$table`.`$key`";
        $scope = Authorization::scopedObjectWhere($type, $idColumn) ?? '1=1';
        $where = $idColumn . ' IN (' . implode(',', $ids) . ") AND ($scope)";
        return self::$DB->transaction(static function () use ($type, $ids, $table, $key, $origin, $where) {
            // Not on link(): fetch() sees an error after the first row (#4671).
            $rows = (array)self::$DB->query(
                "SELECT `$key`, `$origin` FROM `$table` WHERE $where ORDER BY `$key` FOR UPDATE"
            )->fetch(\PDO::FETCH_KEY_PAIR, 'fetch_all')->get();
            $pdo = self::$DB->link();
            if (count($rows) !== count($ids)) {
                throw new \RuntimeException(_('One or more records are unavailable.'), 403);
            }
            if (in_array('imported', $rows, true)) {
                throw new \RuntimeException(_('A record from another server cannot be confirmed as local.'), 409);
            }
            $count = $pdo->exec("UPDATE `$table` SET `$origin` = 'local' WHERE ($where) AND `$origin` = 'unknown'");
            foreach ($rows as $id => $state) {
                if ('unknown' === $state) {
                    Audit::changes(Audit::current(), $type, (int)$id, ['exportOrigin' => ['unknown', 'local']]);
                }
            }
            return (int)$count;
        });
    }
}
