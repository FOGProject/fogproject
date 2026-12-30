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

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\APIToken;
use FOG\Items\Printer;
use FOG\Net\SnapinTransfer;
use FOG\Service\RemoteHostPrinterApply;
use FOG\Service\RemotePrinterCatalog;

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
    // Keep account information, and credential and enrollment fields out of
    // the query itself. Free-form host configuration is sent only on request
    // (HOST_SETTINGS). Parent references use the same local ID namespace.
    const KEYS = [
        'host' => ['id', 'name'],
        'group' => ['id', 'name'],
        'groupassociation' => ['id', 'groupID', 'hostID'],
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

    // The host deployment settings, sent only with hostSettings=1 (#3072).
    // No credential or product key is in this list, and none may be added.
    const HOST_SETTINGS = ['kernel', 'kernelArgs', 'kernelDevice', 'init', 'biosexit', 'efiexit', 'ADDomain', 'ADOU'];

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
        return self::PREFIX . ('groupassociation' === $class ? '/group-memberships' : V2Routes::pathOf($class));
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

    /** @return array<string,string> The v2 name of each host deployment setting, and its model key. */
    public static function hostSettingsFields(): array
    {
        $fields = [];
        foreach (self::HOST_SETTINGS as $key) {
            $fields[V2Name::field($key)] = $key;
        }
        return $fields;
    }

    /** @return array<string,string> The v2 name of each host deployment setting, and its column. */
    public static function hostSettingsColumns(): array
    {
        $columns = RouteRead::_classVars('host')['databaseFields'];
        return array_map(static function (string $key) use ($columns): string {
            return $columns[$key];
        }, self::hostSettingsFields());
    }

    /** @return array Hardware wire names and columns, excluding local metadata. */
    public static function hardwareFields(): array
    {
        return array_diff_key(self::fields('inventory'), array_flip(['id', 'hostId', 'other1', 'other2', self::COLLECTED]));
    }

    /**
     * Whether this database has the observation columns. An older one has not.
     *
     * @throws \RuntimeException 503 when the columns cannot be read. An empty
     *                           list is no answer, so it must not look like an
     *                           older database.
     *
     * @return bool
     */
    public static function hasObservations(): bool
    {
        $columns = DatabaseManager::tableColumns('inventory');
        if (!$columns) {
            throw new \RuntimeException(_('The columns of the inventory table could not be read.'), 503);
        }
        return in_array('iobserverserverid', $columns, true) && in_array('iobservation', $columns, true);
    }

    /** @return array Export data, origin, and the native v2 page envelope. */
    public static function read(
        ReadScope $scope,
        string $class,
        int $limit,
        string $cursor,
        bool $observations = false,
        bool $assignments = false,
        bool $snapins = false,
        bool $settings = false,
        bool $printers = false
    ): array {
        // Outside the transaction, as in V2Handler::_list(): it signs the cursors.
        ETag::key();
        // It can run again (#3799), as the read of a v2 list.
        list($result, $page) = self::$DB->retryTransaction(static function () use ($scope, $class, $limit, $cursor, $observations, $assignments, $snapins, $settings, $printers) {
            $serverId = self::$DB->link()->query(
                'SELECT `peiServerID` FROM `peerExportIdentity` WHERE `peiSlot` = 1'
            )->fetchColumn();
            if (!is_string($serverId) || 1 !== preg_match('/^[0-9a-f]{32}$/D', $serverId)) {
                throw new \RuntimeException('The Remote FOG export server ID is absent or invalid.');
            }
            $membership = 'groupassociation' === $class;
            if ($membership || $observations) {
                Authorization::requireApiPermission('host.view', 'host', 0, 'list');
            }
            $supported = self::hasObservations();
            $where = $membership ? self::membershipWhere() : self::OWNERSHIP[$class];
            $printerExport = 'host' === $class && RemoteHostPrinterApply::supported();
            if ($printers && !$printerExport) {
                throw new \RuntimeException(_('The host printer assignment schema is not installed.'), 503);
            }
            if ('host' === $class && ($snapins || $printers)) {
                $where = "hostPending=0 AND (hostExportOrigin='local' OR (hostExportOrigin='imported'"
                    . " AND EXISTS (SELECT 1 FROM remoteApplyObjects WHERE raoType='host' AND raoLocalID=hostID)))";
            }
            $fields = self::fields($class);
            if ($observations) {
                if (!$supported) {
                    throw new \RuntimeException(_('The inventory observation schema is not installed.'), 503);
                }
                $fields = array_intersect_key($fields, array_flip(['id', 'hostId', self::COLLECTED]))
                    + ['observation' => 'iObservation'];
                $visible = Authorization::scopedObjectWhere('host', '`hosts`.`hostID`') ?? '1=1';
                $where = "`inventory`.`iObserverServerID` = '$serverId' AND `inventory`.`iObservedAt` IS NOT NULL"
                    . ' AND `inventory`.`iObservation` IS NOT NULL AND JSON_LENGTH(`inventory`.`iObservation`) > 0'
                    . " AND `inventory`.`iHostID` IN (SELECT `hostID` FROM `hosts` WHERE ($visible) AND `hostPending`=0"
                    . " AND (`hostExportOrigin`='local' OR (`hostExportOrigin`='imported' AND EXISTS"
                    . " (SELECT 1 FROM `remoteApplyObjects` WHERE `raoType`='host' AND `raoLocalID`=`hosts`.`hostID`))))";
            } elseif ('inventory' === $class && $supported) {
                // A legacy receiver expects every hardware field. Only a
                // complete local capture or an original legacy row can serve it.
                $where .= " AND (`inventory`.`iObserverServerID` IN ('', '$serverId'))"
                    . ' AND (`inventory`.`iObservation` IS NULL OR JSON_LENGTH(`inventory`.`iObservation`) = '
                    . (count(self::hardwareFields()) + 1) . ')';
                $fields['observation'] = 'iObservation';
            }
            $columns = [];
            foreach ($fields as $field => $column) {
                $columns[] = ['db' => $column, 'dt' => $field];
            }
            // listem() takes the route's own read from the scope once, so
            // each run reads with a copy.
            $read = clone $scope;
            $read->useV2List([
                'filter' => [],
                'sort' => [],
                'cursor' => $cursor,
                'bind' => ($observations ? 'peer inventory observations' : ($assignments ? 'peer host image assignments' : 'peer export'))
                    . ($snapins ? ' with snapin assignments' : '')
                    . ($settings ? ' with host settings' : '')
                    . ($printers ? ' with printer assignments' : ''),
                'limit' => $limit,
                'columns' => $columns,
                'where' => $where,
            ]);
            $page = RouteRead::listem($read, $class);
            $data = [];
            $rows = (array)$page['data'];
            if ($membership) {
                $data = self::membershipRows($rows, $serverId);
            } elseif ($observations && $rows) {
                $refs = self::originRefs('host', $rows, $serverId);
                foreach ($rows as $row) {
                    $data[] = [
                        'id' => (int)$row['id'], 'host' => $refs[(int)$row['hostId']],
                        'observerServerId' => $serverId,
                        self::COLLECTED => V1Shape::dateTimeOut($row[self::COLLECTED], V1Shape::TIMESTAMP, RoutePrefixShim::_v1Context()),
                        'hardware' => array_intersect_key((array)json_decode($row['observation'], true), self::hardwareFields()),
                    ];
                }
            } else {
                foreach ($rows as $row) {
                    $record = self::project($class, $row);
                    if (isset($row['observation'])) {
                        $record = array_intersect_key((array)json_decode($row['observation'], true), self::hardwareFields()) + $record;
                    }
                    $data[] = $record;
                }
            }
            if ('host' === $class && $assignments) {
                $refs = self::imageAssignments($data);
                foreach ($data as &$record) {
                    if (array_key_exists($record['id'], $refs)) {
                        $record['imageAssignment'] = $refs[$record['id']];
                    }
                }
                unset($record);
            }
            if ('host' === $class && $settings) {
                $values = self::hostSettings($data);
                foreach ($data as &$record) {
                    if (isset($values[$record['id']])) {
                        $record['settings'] = $values[$record['id']];
                    }
                }
                unset($record);
            }
            if ('host' === $class && ($snapins || $printers)) {
                $snapinRefs = $snapins ? self::snapinAssignments($data) : [];
                $printerRefs = $printers ? self::printerAssignments($data) : [];
                $hostRefs = $data ? self::originRefs('host', array_map(static function (array $record): array {
                    return ['hostId' => $record['id']];
                }, $data), $serverId) : [];
                foreach ($data as &$record) {
                    if (isset($snapinRefs[$record['id']])) {
                        $record['snapinHost'] = $hostRefs[$record['id']];
                        $record['snapinAssignmentIds'] = $snapinRefs[$record['id']];
                    }
                    if (isset($printerRefs[$record['id']])) {
                        $record['printerHost'] = $hostRefs[$record['id']];
                        $record['printerAssignmentIds'] = $printerRefs[$record['id']];
                    }
                }
                unset($record);
            }
            $result = [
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
            if ($supported && ('host' === $class || $observations)) {
                $result['inventoryObservations'] = 1;
            }
            if ('host' === $class) {
                $result['imageAssignments'] = 1;
                $result['snapinAssignments'] = 1;
                $result['hostSettings'] = 1;
            }
            if ($printerExport) {
                $result['printerAssignments'] = 1;
            }
            return [$result, $page];
        });
        // After the transaction, so that a second run adds no second header.
        RouteResponse::emitLinkHeader($page);

        return $result;
    }

    /**
     * Only the selected, visible hosts contribute records. An unavailable
     * image is omitted, while a visible unassigned host has an explicit null.
     * `imagetransfer.pull` is enough: the pull list already gives the ID,
     * name and generation for it, and the replication token holds no
     * `image.view`.
     *
     * @return array<int,array{id:int,generation:int}|null>
     */
    private static function imageAssignments(array $hosts): array
    {
        if (!$hosts || RouteAuth::bearerTokenID() < 1
            || !Authorization::can('imagetransfer.pull')
        ) {
            return [];
        }
        $ids = array_column($hosts, 'id');
        $scope = Authorization::scopedObjectWhere('image', '`images`.`imageID`') ?? '1=1';
        $query = self::$DB->link()->prepare(
            'SELECT hostID, hostImage, imageID, imageGeneration FROM hosts LEFT JOIN images ON imageID=hostImage'
            . ' AND imageEnabled=1 AND imageAllowRemotePull=1 AND imageWimSourceID IS NULL AND (' . $scope . ')'
            . ' WHERE hostID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $query->execute($ids);
        $refs = [];
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            // NULL casts to 0, and 0 is "no image" too.
            if ((int)$row['hostImage'] < 1) {
                $refs[(int)$row['hostID']] = null;
            } elseif (null !== $row['imageID'] && Authorization::objectInScope('image', (int)$row['imageID'])) {
                $refs[(int)$row['hostID']] = ['id' => (int)$row['imageID'], 'generation' => (int)$row['imageGeneration']];
            }
        }
        return $refs;
    }

    /**
     * The deployment settings of the hosts of the page that this server owns.
     * With snapin assignments a page also holds hosts that another server
     * owns, and those get none.
     *
     * @return array<int,array<string,string>> Host ID => v2 name => value.
     */
    private static function hostSettings(array $hosts): array
    {
        if (!$hosts) {
            return [];
        }
        $ids = array_column($hosts, 'id');
        $fields = self::hostSettingsColumns();
        $query = self::$DB->link()->prepare(
            'SELECT `hostID`, `' . implode('`, `', $fields) . "` FROM `hosts` WHERE `hostExportOrigin` = 'local'"
            . ' AND `hostID` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $query->execute($ids);
        $values = [];
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            foreach ($fields as $field => $column) {
                $values[(int)$row['hostID']][$field] = (string)$row[$column];
            }
        }
        return $values;
    }

    /** @return array<int,list<int>> Complete ordered assignments of visible hosts. */
    private static function snapinAssignments(array $hosts): array
    {
        $token = RouteAuth::bearerTokenID();
        if (!$hosts || $token < 1 || !Authorization::can(SnapinTransfer::PERMISSION)
            || !SnapinTransfer::explicitScope(new APIToken($token))
            || !HttpsOnly::requestIsHttps($_SERVER, (string)self::getSetting('FOG_API_TRUSTED_PROXIES'))
        ) {
            return [];
        }
        $ids = array_column($hosts, 'id');
        $scope = Authorization::scopedObjectWhere('snapin', '`snapins`.`sID`') ?? '1=1';
        $columns = DatabaseManager::tableColumns('snapinAssoc');
        if (!in_array('saremoteorigin', $columns, true)) {
            return [];
        }
        $query = self::$DB->link()->prepare(
            'SELECT saHostID, sID FROM snapinAssoc LEFT JOIN snapins ON sID=saSnapinID'
            . ' AND sAllowRemotePull=1 AND sHash REGEXP ? AND sSize >= 0 AND (' . $scope . ')'
            . " WHERE saRemoteOrigin='' AND saHostID IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
            . ' ORDER BY saHostID, saSequence, saID LIMIT 100001'
        );
        $query->execute(array_merge(['^[0-9a-fA-F]{128}$'], $ids));
        // A scope hook can query the database. Drain the unbuffered result first.
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) > 100000) {
            return [];
        }
        $refs = array_fill_keys($ids, []);
        foreach ($rows as $row) {
            $host = (int)$row['saHostID'];
            if (!isset($refs[$host])) {
                continue;
            }
            $snapin = (int)$row['sID'];
            if ($snapin < 1 || !Authorization::objectInScope('snapin', $snapin)) {
                // An unavailable assignment cannot authorize a removal on the receiver.
                unset($refs[$host]);
                continue;
            }
            $refs[$host][] = $snapin;
        }
        return $refs;
    }

    /** Direct, locally assigned printer references visible to the paired token. */
    private static function printerAssignments(array $hosts): array
    {
        $token = RouteAuth::bearerTokenID();
        if (!$hosts || $token < 1
            || !RemotePrinterCatalog::mayExport(new APIToken($token))
            || !HttpsOnly::requestIsHttps($_SERVER, (string)self::getSetting('FOG_API_TRUSTED_PROXIES'))
        ) {
            return [];
        }
        $ids = array_column($hosts, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $scope = Authorization::scopedObjectWhere('printer', 'pID') ?? '1=1';
        $query = self::$DB->link()->prepare(
            "SELECT paHostID,pID,pConfig FROM printerAssoc JOIN printers ON pID=paPrinterID
             WHERE paRemoteApplied=0 AND paHostID IN ($marks) AND ($scope)
             ORDER BY paHostID,pID LIMIT 100001"
        );
        $query->execute($ids);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) > 100000) {
            return [];
        }
        $refs = [];
        foreach ($ids as $id) {
            if (Authorization::objectInScope('host', $id)) {
                $refs[$id] = [];
            }
        }
        $visible = [];
        foreach ($rows as $row) {
            $host = (int)$row['paHostID'];
            $printer = (int)$row['pID'];
            if (isset($refs[$host]) && ($visible[$printer] ??= Printer::knownType((string)$row['pConfig']) !== null
                && Authorization::objectInScope('printer', $printer))) {
                $refs[$host][] = $printer;
            }
        }
        return $refs;
    }

    /** @return string Restrict both endpoints before counting or paging. */
    private static function membershipWhere(): string
    {
        $clauses = [
            "NOT EXISTS (SELECT 1 FROM `remoteApplyObjects` WHERE `raoType` = 'groupassociation'"
                . ' AND `raoLocalID` = `groupMembers`.`gmID`)',
        ];
        foreach (['group' => 'groups', 'host' => 'hosts'] as $type => $table) {
            $column = "`$table`.`{$type}ID`";
            $scope = Authorization::scopedObjectWhere($type, $column) ?? '1=1';
            $pending = 'host' === $type ? ' AND `hostPending` = 0' : '';
            $clauses[] = "`groupMembers`.`gm" . ucfirst($type) . "ID` IN (SELECT $column FROM `$table`"
                . " WHERE ($scope)$pending AND (`{$type}ExportOrigin` = 'local'"
                . " OR (`{$type}ExportOrigin` = 'imported' AND EXISTS (SELECT 1 FROM `remoteApplyObjects`"
                . " WHERE `raoType` = '$type' AND `raoLocalID` = $column))))";
        }
        return implode(' AND ', $clauses);
    }

    /** @return array Memberships carry their own owner and each endpoint's origin. */
    private static function membershipRows(array $rows, string $serverId): array
    {
        if (!$rows) {
            return [];
        }
        $refs = [];
        foreach (['group', 'host'] as $type) {
            $refs[$type] = self::originRefs($type, $rows, $serverId);
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int)$row['id'], 'ownerServerId' => $serverId,
                'group' => $refs['group'][$row['groupId']], 'host' => $refs['host'][$row['hostId']],
            ];
        }
        return $out;
    }

    /**
     * The stable reference of each host or group that the rows name: the
     * server that owns it and its ID there. An object with no binding is this
     * server's own.
     *
     * @param string $type     host or group.
     * @param array  $rows     Export rows with a hostId or a groupId. Not empty.
     * @param string $serverId The export ID of this server.
     *
     * @return array Local ID => serverId, type and id.
     */
    private static function originRefs(string $type, array $rows, string $serverId): array
    {
        $ids = array_unique(array_map('intval', array_column($rows, $type . 'Id')));
        $table = 'host' === $type ? 'hosts' : 'groups';
        $bound = self::$DB->link()->query(
            "SELECT `raoLocalID`, `raoServerID`, `raoSourceID` FROM `remoteApplyObjects`"
            . " JOIN `$table` ON `{$type}ID` = `raoLocalID` AND `{$type}ExportOrigin` = 'imported'"
            . " WHERE `raoType` = '$type' AND `raoLocalID` IN (" . implode(',', $ids) . ')'
        )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        $refs = [];
        foreach ($ids as $id) {
            $refs[$id] = [
                'serverId' => $bound[$id]['raoServerID'] ?? $serverId,
                'type' => $type,
                'id' => (int)($bound[$id]['raoSourceID'] ?? $id),
            ];
        }
        return $refs;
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
