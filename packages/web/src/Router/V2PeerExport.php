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
    const VERSION = 1;
    const COLLECTIONS = [
        'host' => 'hosts',
        'group' => 'groups',
        'macaddressassociation' => 'mac-addresses',
        'inventory' => 'inventories',
    ];

    // Wire field => database column. Keep free-form host configuration,
    // account information, and credential and enrollment fields out of
    // the query itself. Parent references use the same local ID namespace.
    const FIELDS = [
        'host' => [
            'id' => 'hostID', 'name' => 'hostName',
        ],
        'group' => [
            'id' => 'groupID', 'name' => 'groupName',
        ],
        'macaddressassociation' => [
            'id' => 'hmID', 'hostId' => 'hmHostID', 'mac' => 'hmMAC',
            'primary' => 'hmPrimary', 'pending' => 'hmPending',
        ],
        'inventory' => [
            'id' => 'iID', 'hostId' => 'iHostID', 'collectedAt' => 'iObservedAt',
            'other1' => 'iOtherTag', 'other2' => 'iOtherTag1',
            'sysman' => 'iSysman', 'sysproduct' => 'iSysproduct', 'sysversion' => 'iSysversion',
            'sysserial' => 'iSysserial', 'sysuuid' => 'iSystemUUID', 'systype' => 'iSystype',
            'biosversion' => 'iBiosversion', 'biosvendor' => 'iBiosvendor', 'biosdate' => 'iBiosdate',
            'mbman' => 'iMbman', 'mbproductname' => 'iMbproductname', 'mbversion' => 'iMbversion',
            'mbserial' => 'iMbserial', 'mbasset' => 'iMbasset', 'cpuman' => 'iCpuman',
            'cpuversion' => 'iCpuversion', 'cpucurrent' => 'iCpucurrent', 'cpumax' => 'iCpumax',
            'mem' => 'iMem', 'memserials' => 'iMemSerials', 'hdmodel' => 'iHdmodel',
            'hdserial' => 'iHdserial', 'hdfirmware' => 'iHdfirmware', 'caseman' => 'iCaseman',
            'casever' => 'iCasever', 'caseserial' => 'iCaseserial', 'caseasset' => 'iCaseasset',
            'gpuvendors' => 'iGpuvendors', 'gpuproducts' => 'iGpuproducts',
        ],
    ];

    const INTEGER_FIELDS = ['id', 'hostId'];
    const BOOLEAN_FIELDS = ['primary', 'pending'];
    const OWNERSHIP = [
        'host' => "`hosts`.`hostExportOrigin` = 'local'",
        'group' => "`groups`.`groupExportOrigin` = 'local'",
        'macaddressassociation' => "`hostMAC`.`hmHostID` IN (SELECT `hostID` FROM `hosts` WHERE `hostExportOrigin` = 'local')",
        'inventory' => "`inventory`.`iHostID` IN (SELECT `hostID` FROM `hosts` WHERE `hostExportOrigin` = 'local')",
    ];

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
            foreach (self::FIELDS[$class] as $field => $column) {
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
        foreach (self::FIELDS[$class] as $field => $column) {
            $value = $row[$field];
            if (in_array($field, self::INTEGER_FIELDS, true)) {
                $out[$field] = (int)$value;
            } elseif (in_array($field, self::BOOLEAN_FIELDS, true)) {
                $out[$field] = (bool)$value;
            } elseif ('collectedAt' === $field) {
                $out[$field] = V1Shape::dateTimeOut($value, V1Shape::TIMESTAMP, RoutePrefixShim::_v1Context());
            } else {
                $out[$field] = (string)$value;
            }
        }
        return $out;
    }
}
