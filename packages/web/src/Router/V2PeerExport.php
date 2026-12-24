<?php
/**
 * Source-owned objects for Remote FOG.
 *
 * PHP version 7.4+
 *
 * @category V2PeerExport
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;

/**
 * The export wire format is independent of the editable resource fields.
 *
 * @category V2PeerExport
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2PeerExport extends FOGBase
{
    /**
     * The path in front of the v2 path of each class. It holds no version:
     * only the major version of the API is in a path (ADR 0050).
     */
    const PREFIX = '/remote-export';
    // The version of the export contract. The body carries it.
    const VERSION = 1;
    /**
     * The one export field that is no key of its model: when the hardware of
     * a host was last reported (Inventory::recordCollected()).
     */
    const COLLECTED = 'collectedAt';

    // The model keys each class sends. fields() gives them their v2 names.
    // Keep free-form host configuration, account information, and credential
    // and enrollment fields out of the query itself. Parent references use
    // the same local ID namespace.
    const KEYS = [
        'host' => ['id', 'name'],
        'group' => ['id', 'name'],
        'macaddressassociation' => ['id', 'hostID', 'mac', 'primary', 'pending'],
        'inventory' => [
            'id', 'hostID', 'other1', 'other2',
            'sysman', 'sysproduct', 'sysversion', 'sysserial', 'sysuuid', 'systype',
            'biosversion', 'biosvendor', 'biosdate',
            'mbman', 'mbproductname', 'mbversion', 'mbserial', 'mbasset',
            'cpuman', 'cpuversion', 'cpucurrent', 'cpumax', 'mem', 'memserials',
            'hdmodel', 'hdserial', 'hdfirmware',
            'caseman', 'casever', 'caseserial', 'caseasset',
            'gpuvendors', 'gpuproducts',
        ],
    ];

    const INTEGER_FIELDS = ['id', 'hostId'];
    const BOOLEAN_FIELDS = ['primary', 'pending'];
    // A pending host waits for an administrator, so this server does not own
    // it yet. A pending MAC of an approved host is sent, with its flag.
    const OWNERSHIP = [
        'host' => "`hosts`.`hostExportOrigin` = 'local' AND `hosts`.`hostPending` = 0",
        'group' => "`groups`.`groupExportOrigin` = 'local'",
        'macaddressassociation' => '`hostMAC`.`hmHostID` IN (' . self::OWNED_HOSTS . ')',
        'inventory' => '`inventory`.`iHostID` IN (' . self::OWNED_HOSTS . ')',
    ];
    const OWNED_HOSTS = "SELECT `hostID` FROM `hosts` WHERE `hostExportOrigin` = 'local' AND `hostPending` = 0";

    /**
     * The export path of a class: the path of its v2 resource, after PREFIX.
     *
     * @param string $class The lowercased class.
     *
     * @return string
     */
    public static function pathOf(string $class): string
    {
        return self::PREFIX . V2Routes::pathOf($class);
    }

    /**
     * The fields of a class: the name the v2 resource gives each one, and its
     * column.
     *
     * @param string $class The lowercased class.
     *
     * @return array v2 name => column
     */
    public static function fields(string $class): array
    {
        $columns = RouteRead::_classVars($class)['databaseFields'];
        $fields = [];
        foreach (self::KEYS[$class] as $key) {
            $fields[V2Name::field($key)] = $columns[$key];
        }
        if ('inventory' === $class) {
            $fields[self::COLLECTED] = 'iObservedAt';
        }
        return $fields;
    }

    /** @return array Export data, origin, and the native v2 page envelope. */
    public static function read(ReadScope $scope, string $class, int $limit, string $cursor): array
    {
        return self::$DB->transaction(static function () use ($scope, $class, $limit, $cursor) {
            $serverId = self::$DB->link()->query(
                'SELECT `peiServerID` FROM `peerExportIdentity` WHERE `peiSlot` = 1'
            )->fetchColumn();
            if (!is_string($serverId) || 1 !== preg_match('/^[0-9a-f]{32}$/D', $serverId)) {
                throw new \RuntimeException('The Remote FOG export server ID is absent or invalid.');
            }
            $columns = [];
            foreach (self::fields($class) as $field => $column) {
                $columns[] = ['db' => $column, 'dt' => $field];
            }
            $scope->useV2List([
                'filter' => [],
                'sort' => [],
                'cursor' => $cursor,
                'limit' => $limit,
                'columns' => $columns,
                'where' => self::OWNERSHIP[$class],
            ]);
            $page = RouteRead::listem($scope, $class);
            $data = [];
            foreach ((array)$page['data'] as $row) {
                $data[] = self::project($class, $row);
            }
            RouteResponse::emitLinkHeader($page);

            return [
                'version' => self::VERSION,
                'serverId' => $serverId,
                'data' => $data,
                'page' => [
                    'limit' => $limit,
                    'returned' => count($data),
                    'total' => (int)$page['recordsFiltered'],
                    'nextCursor' => $page['nextCursor'],
                    'prevCursor' => $page['prevCursor'],
                ],
                'links' => ['next' => $page['nextUrl'], 'prev' => $page['prevUrl']],
            ];
        });
    }

    /** @return array The closed wire representation of an export row. */
    public static function project(string $class, array $row): array
    {
        $out = [];
        foreach (array_keys(self::fields($class)) as $field) {
            $value = $row[$field];
            if (in_array($field, self::INTEGER_FIELDS, true)) {
                $out[$field] = (int)$value;
            } elseif (in_array($field, self::BOOLEAN_FIELDS, true)) {
                $out[$field] = (bool)$value;
            } elseif (self::COLLECTED === $field) {
                $out[$field] = V1Shape::dateTimeOut($value, V1Shape::TIMESTAMP, RoutePrefixShim::_v1Context());
            } else {
                $out[$field] = (string)$value;
            }
        }
        return $out;
    }
}
