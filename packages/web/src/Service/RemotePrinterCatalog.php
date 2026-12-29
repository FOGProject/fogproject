<?php

namespace FOG\Service;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Exception\DuplicateKey;
use FOG\Items\APIToken;
use FOG\Items\Printer;

/** The narrow peer export and explicit destination mappings. */
final class RemotePrinterCatalog extends FOGBase
{
    const PERMISSION = 'printercatalog.export';
    const PATH = '/api/v1/printercatalog';
    const MAX_BYTES = 262144;

    public static function mayExport(APIToken $token): bool
    {
        // The extra scope is explicit even on an administrator's wildcard
        // token. The token need not carry the broader local printer API scope.
        return $token->namesScope(self::PERMISSION)
            && Authorization::can(self::PERMISSION)
            && Authorization::covers(Authorization::ownerPermissions((int)$token->get('userID')), 'printer.view');
    }

    /** The export identity of this server, or '' when it has none. */
    public static function serverId(): string
    {
        $server = (string)(RemotePull::rows('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot=1')[0]['peiServerID'] ?? '');
        return self::validServer($server) ? $server : '';
    }

    public static function export(string $server, int $after, int $limit, int $source = 0): array
    {
        $scope = Authorization::scopedObjectWhere('printer', 'pID') ?: '1=1';
        $field = $source ? 'pID=?' : 'pID>?';
        $data = [];
        $next = null;
        do {
            $rows = RemotePull::rows(
                "SELECT pID,pAlias,pConfig,TRIM(COALESCE(pDefFile,''))<>'' AS hasDriver,
                    TRIM(COALESCE(pConfigFile,''))<>'' AS hasConfig
                 FROM printers WHERE $field AND ($scope) ORDER BY pID LIMIT 100",
                [$source ?: $after]
            );
            foreach ($rows as $row) {
                $after = (int)$row['pID'];
                $type = Printer::knownType((string)$row['pConfig']);
                // A row of an unknown type does not load as a printer here.
                if (null === $type || !Authorization::objectInScope('printer', $after)) {
                    continue;
                }
                if (count($data) === $limit) {
                    $next = $data[count($data)-1]['id'];
                    break 2;
                }
                $data[] = [
                    'id' => $after, 'name' => (string)$row['pAlias'],
                    'type' => $type,
                    'hasDriver' => (bool)$row['hasDriver'], 'hasConfig' => (bool)$row['hasConfig'],
                ];
            }
        } while (!$source && count($rows) === 100);
        return ['serverId' => $server, 'data' => $data, 'next' => $next];
    }

    private static function validServer(string $server): bool
    {
        return 1 === preg_match('/\A[0-9a-f]{32}\z/', $server);
    }

    /** Validate and project only the documented fields from the pinned peer. */
    public static function decode(string $body, int $after = 0, int $source = 0): array
    {
        $doc = json_decode($body, true);
        if (!is_array($doc) || !is_string($doc['serverId'] ?? null) || !self::validServer($doc['serverId'])
            || !is_array($doc['data'] ?? null) || count($doc['data']) > ($source ? 1 : 100)
            || !array_key_exists('next', $doc)) {
            throw self::invalid();
        }
        $data = [];
        $last = $after;
        foreach ($doc['data'] as $row) {
            if (!is_int($row['id'] ?? null) || $row['id'] <= $last || $row['id'] > 2147483647
                || ($source && $row['id'] !== $source)
                || !is_string($row['name'] ?? null) || mb_strlen($row['name']) > 250
                || !in_array($row['type'] ?? null, Printer::TYPES, true)
                || !is_bool($row['hasDriver'] ?? null) || !is_bool($row['hasConfig'] ?? null)) {
                throw self::invalid();
            }
            $last = $row['id'];
            $data[] = array_intersect_key($row, array_flip(['id', 'name', 'type', 'hasDriver', 'hasConfig']));
        }
        $next = $doc['next'];
        if ($next !== null && ($source || !$data || $next !== $last)) {
            throw self::invalid();
        }
        return ['serverId' => $doc['serverId'], 'data' => $data, 'next' => $next];
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException(_('The source sent an invalid printer catalog.'), 502);
    }

    public static function localPrinters(): array
    {
        Authorization::assertPermission('printer.view');
        $scope = Authorization::scopedObjectWhere('printer', 'pID') ?: '1=1';
        $rows = RemotePull::rows("SELECT pID AS id,pAlias AS name FROM printers WHERE ($scope) ORDER BY pAlias,pID");
        return array_values(array_filter($rows, static fn (array $row): bool => Authorization::objectInScope('printer', (int)$row['id'])));
    }

    public static function links(int $peer, string $server, array $data): array
    {
        if (!$data) {
            return [];
        }
        $ids = array_column($data, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = RemotePull::rows(
            "SELECT rprSourceID,rprLocalID FROM remotePrinters WHERE rprPeerID=? AND rprSourceServer=? AND rprSourceID IN ($marks)",
            array_merge([$peer, $server], $ids)
        );
        $links = [];
        foreach ($rows as $row) {
            $id = (int)$row['rprLocalID'];
            $links[(int)$row['rprSourceID']] = Authorization::objectInScope('printer', $id) ? $id : null;
        }
        return $links;
    }

    /** Write an explicit mapping and any new local printer in one transaction. */
    public static function map(
        int $peer,
        string $server,
        int $source,
        int $expected,
        int $target,
        ?array $local,
        callable $pairLock
    ): array {
        return self::$DB->retryTransaction(static function () use ($peer, $server, $source, $expected, $target, $local, $pairLock): array {
            $pairLock();
            Authorization::resetCache();
            SiteScope::forgetCaches();
            Authorization::assertPermission('remoteserver.edit');
            Authorization::assertPermission('printer.view');
            if (!self::validServer($server) || $source < 1 || $expected < 0 || ($local === null && $target < 1)) {
                throw new \InvalidArgumentException(_('Choose a source printer and a local target.'), 400);
            }
            $key = [$peer, $server, $source];
            $where = ' WHERE rprPeerID=? AND rprSourceServer=? AND rprSourceID=?';
            $row = RemotePull::rows('SELECT rprLocalID FROM remotePrinters' . $where . ' FOR UPDATE', $key)[0] ?? [];
            $current = (int)($row['rprLocalID'] ?? 0);
            if ($current !== $expected) {
                throw new \RuntimeException(_('The printer mapping changed. Reload the catalog and review it again.'), 409);
            }
            if ($current) {
                self::checkLocal($current);
            }
            if ($local !== null) {
                Authorization::assertPermission('printer.create');
                $target = self::createLocal($local);
            }
            self::checkLocal($target);
            if (!$current) {
                RemotePull::write(
                    'INSERT INTO remotePrinters (rprPeerID,rprSourceServer,rprSourceID,rprLocalID) VALUES (?,?,?,?)',
                    array_merge($key, [$target])
                );
            } elseif ($current !== $target) {
                RemotePull::write('UPDATE remotePrinters SET rprLocalID=?' . $where, array_merge([$target], $key));
            }
            return ['localId' => $target, 'previousId' => $current];
        });
    }

    private static function checkLocal(int $id): void
    {
        if (!Authorization::objectInScope('printer', $id)
            || !RemotePull::rows('SELECT pID FROM printers WHERE pID=? LOCK IN SHARE MODE', [$id])) {
            throw new \RuntimeException(_('The local printer is unavailable.'), 404);
        }
    }

    private static function createLocal(array $fields): int
    {
        $printer = new Printer();
        $lengths = ['name' => 250, 'description' => 1024, 'config' => 10, 'ip' => 255, 'port' => 255,
            'model' => 250, 'file' => 4096, 'configFile' => 255, 'uri' => 1024];
        foreach ($lengths as $field => $limit) {
            $value = $fields[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $limit || strpos($value, "\0") !== false) {
                throw new \InvalidArgumentException(_('A local printer field is invalid.'), 400);
            }
            $fields[$field] = trim($value);
        }
        $type = Printer::normalizeType($fields['config']);
        if ($fields['name'] === '' || ($type === 'Local' && $fields['ip'] === '')) {
            throw new \InvalidArgumentException(_('Enter a name and, for TCP/IP printers, an IP address or hostname.'), 400);
        }
        $fields['config'] = $type;
        $fields['port'] = Printer::defaultPort($type, $fields['port']);
        foreach (array_keys($lengths) as $field) {
            $printer->set($field, $fields[$field]);
        }
        $printer->plainInsert();
        try {
            if (!$printer->save()) {
                throw new \RuntimeException(_('The local printer could not be saved.'), 500);
            }
        } catch (DuplicateKey $error) {
            throw new \RuntimeException(_('A local printer already exists with this name. Select it explicitly or use another name.'), 409, $error);
        }
        return (int)$printer->get('id');
    }
}
