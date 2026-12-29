<?php

namespace FOG\Service;

use FOG\Audit\Audit;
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
    /** The key of one link: the pairing, the source server and the source printer. */
    private const LINK = ' WHERE rprPeerID=? AND rprSourceServer=? AND rprSourceID=?';

    /**
     * Whether this token may read the catalog.
     *
     * @param APIToken $token The Bearer token of the request.
     *
     * @return bool
     */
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
        return RemoteApply::serverId($server) ? $server : '';
    }

    /**
     * One page of the printers that the caller may see.
     *
     * @param string $server The export identity of this server.
     * @param int    $after  The cursor, or 0.
     * @param int    $limit  The most printers on the page.
     * @param int    $source One printer, or 0 for a page.
     *
     * @return array serverId, data and next
     */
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

    /**
     * Validate and project only the documented fields from the pinned peer.
     *
     * @param string $body   The answer of the source.
     * @param int    $after  The cursor that the request sent, or 0.
     * @param int    $source The one printer that the request asked for, or 0.
     *
     * @throws \RuntimeException 502
     *
     * @return array serverId, data and next
     */
    public static function decode(string $body, int $after = 0, int $source = 0): array
    {
        $doc = json_decode($body, true);
        if (!is_array($doc) || !is_string($doc['serverId'] ?? null) || !RemoteApply::serverId($doc['serverId'])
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
                // A newer source can know a type that this server does not.
                || !is_string($row['type'] ?? null) || '' === trim($row['type']) || mb_strlen($row['type']) > 64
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

    /**
     * The error for an answer that is not a printer catalog.
     *
     * @return \RuntimeException 502
     */
    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException(_('The source sent an invalid printer catalog.'), 502);
    }

    /**
     * Refuses a printer that is not the one the administrator saw in the list.
     *
     * @param array  $page   The fresh answer of the source, for one printer.
     * @param string $server The server ID that the list showed.
     * @param string $name   The name that the list showed.
     * @param string $type   The type that the list showed.
     *
     * @throws \RuntimeException 409
     *
     * @return void
     */
    public static function checkReviewed(array $page, string $server, string $name, string $type): void
    {
        $now = $page['data'][0] ?? null;
        // The request boot trims every posted value, so both sides are trimmed.
        $same = static function (string $source, string $posted): bool {
            return trim(str_replace("\0", '', $source)) === trim($posted);
        };
        if (null === $now || $server !== $page['serverId'] || !$same($now['name'], $name) || !$same($now['type'], $type)) {
            throw new \RuntimeException(_('This printer changed on the source server. Nothing was saved. Reload the list and choose the printer again.'), 409);
        }
        if (null === Printer::knownType($now['type'])) {
            throw new \RuntimeException(_('This server does not know the type of this printer. Update this FOG server, then try again.'), 409);
        }
    }

    /** The links are written on the main server only. */
    public static function mainServer(): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Printer links are changed on the main server. Open this page there.'), 403);
        }
    }

    /**
     * The local printers that the user may see.
     *
     * @return array[] id and name
     */
    public static function localPrinters(): array
    {
        Authorization::assertPermission('printer.view');
        $scope = Authorization::scopedObjectWhere('printer', 'pID') ?: '1=1';
        $rows = RemotePull::rows("SELECT pID AS id,pAlias AS name FROM printers WHERE ($scope) ORDER BY pAlias,pID");
        return array_values(array_filter($rows, static fn (array $row): bool => Authorization::objectInScope('printer', (int)$row['id'])));
    }

    /**
     * The local printers that these source printers are linked to.
     *
     * @param int     $peer   The pairing.
     * @param string  $server The source server.
     * @param array[] $data   The source printers.
     *
     * @return array source printer ID => local printer ID. The value is null
     *               for a link to a printer that the user may not see. A
     *               source printer with no link has no entry.
     */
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

    /**
     * Every link of a pairing, for goneLinks(). Read it before the source
     * answers: a link that is made later can be to a newer source printer.
     *
     * @param int $peer The pairing.
     *
     * @return array[] server, source and local
     */
    public static function allLinks(int $peer): array
    {
        return RemotePull::rows(
            'SELECT rprSourceServer AS server,rprSourceID AS source,rprLocalID AS local FROM remotePrinters
             WHERE rprPeerID=? ORDER BY rprSourceServer,rprSourceID',
            [$peer]
        );
    }

    /**
     * The links whose source printer the source does not list any more.
     *
     * A page covers the IDs from its cursor to its next cursor. The last page
     * covers the rest, and the links to an earlier server ID of the source.
     *
     * @param array[] $links allLinks().
     * @param array   $page  The answer of the source, from decode().
     * @param int     $after The cursor of that page, or 0.
     *
     * @return array[] server, source and local. Without the links to a local
     *                 printer that the user may not see.
     */
    public static function goneLinks(array $links, array $page, int $after): array
    {
        $listed = array_flip(array_column($page['data'], 'id'));
        return array_values(array_filter($links, static function (array $link) use ($page, $after, $listed): bool {
            $id = (int)$link['source'];
            $covered = $link['server'] === $page['serverId']
                ? $id > $after && (null === $page['next'] || $id <= $page['next'])
                : null === $page['next'];
            return $covered && !($link['server'] === $page['serverId'] && isset($listed[$id]))
                && Authorization::objectInScope('printer', (int)$link['local']);
        }));
    }

    /**
     * Refuses a map that names no source printer or no local target.
     *
     * @param string     $server   The server ID that the list showed.
     * @param int        $source   The source printer.
     * @param int        $expected The local printer that the list showed, or 0.
     * @param int        $target   The local printer to map to.
     * @param array|null $local    The fields of a new local printer, or null.
     *
     * @throws \InvalidArgumentException 400
     *
     * @return void
     */
    public static function checkChoice(string $server, int $source, int $expected, int $target, ?array $local): void
    {
        if (!RemoteApply::serverId($server) || $source < 1 || $source > 2147483647 || $expected < 0 || (null === $local && $target < 1)) {
            throw new \InvalidArgumentException(_('Choose a source printer and a local target.'), 400);
        }
    }

    /**
     * Write an explicit mapping and any new local printer in one transaction.
     *
     * @param int        $peer     The pairing.
     * @param string     $server   The source server.
     * @param int        $source   The source printer.
     * @param int        $expected The local printer that the list showed, or 0.
     * @param int        $target   The local printer to map to, without $local.
     * @param array|null $local    The fields of a new local printer, or null.
     * @param callable   $pairLock Locks the pairing, and refuses a changed one.
     *
     * @return array localId
     */
    public static function map(
        int $peer,
        string $server,
        int $source,
        int $expected,
        int $target,
        ?array $local,
        callable $pairLock
    ): array {
        self::mainServer();
        self::checkChoice($server, $source, $expected, $target, $local);
        return self::$DB->retryTransaction(static function () use ($peer, $server, $source, $expected, $target, $local, $pairLock): array {
            $key = [$peer, $server, $source];
            $current = self::lockLink($key, $expected, $pairLock);
            if ($local !== null) {
                // The printer page keeps a new printer too when a plugin hides it
                // from its creator. This is the ID of the insert, never a posted one.
                Authorization::assertPermission('printer.create');
                $target = self::createLocal($local);
            } else {
                self::checkLocal($target);
            }
            if (!$current) {
                RemotePull::write(
                    'INSERT INTO remotePrinters (rprPeerID,rprSourceServer,rprSourceID,rprLocalID) VALUES (?,?,?,?)',
                    array_merge($key, [$target])
                );
            } elseif ($current !== $target) {
                RemotePull::write('UPDATE remotePrinters SET rprLocalID=?' . self::LINK, array_merge([$target], $key));
            }
            if ($current !== $target) {
                self::audit($peer, 'map', sprintf(
                    'source printer %d of server %s: local printer %d, before %d%s',
                    $source,
                    $server,
                    $target,
                    $current,
                    $local === null ? '' : ', created here'
                ));
            }
            return ['localId' => $target];
        });
    }

    /** Removes a link. The local printer stays as it is. */
    public static function unlink(int $peer, string $server, int $source, int $expected, callable $pairLock): void
    {
        self::mainServer();
        self::$DB->retryTransaction(static function () use ($peer, $server, $source, $expected, $pairLock): void {
            $key = [$peer, $server, $source];
            if (!self::lockLink($key, $expected, $pairLock)) {
                throw new \InvalidArgumentException(_('This printer has no local printer. Reload the list.'), 400);
            }
            RemotePull::write('DELETE FROM remotePrinters' . self::LINK, $key);
            self::audit($peer, 'unlink', sprintf('source printer %d of server %s: no local printer, before %d', $source, $server, $expected));
        });
    }

    /**
     * Removes every link of a pairing, for a new address: an ID of the old
     * source means nothing on another one. Runs in the caller's transaction.
     *
     * @return bool whether there was a link
     */
    public static function forget(int $peer): bool
    {
        $rows = RemotePull::rows('SELECT rprSourceID FROM remotePrinters WHERE rprPeerID=? FOR UPDATE', [$peer]);
        if (!$rows) {
            return false;
        }
        RemotePull::write('DELETE FROM remotePrinters WHERE rprPeerID=?', [$peer]);
        self::audit($peer, 'unlink', sprintf('new address: %d printer links removed', count($rows)));
        return true;
    }

    /**
     * The checks that a map and an unlink share, inside the transaction: the
     * pairing, the permissions, and the link that the administrator saw.
     *
     * @param array    $key      The pairing, the source server and the source printer.
     * @param int      $expected The local printer that the list showed, or 0.
     * @param callable $pairLock Locks the pairing, and refuses a changed one.
     *
     * @return int The linked local printer, or 0.
     */
    private static function lockLink(array $key, int $expected, callable $pairLock): int
    {
        $pairLock();
        Authorization::resetCache();
        SiteScope::forgetCaches();
        Authorization::assertPermission('remoteserver.edit');
        Authorization::assertPermission('printer.view');
        $row = RemotePull::rows('SELECT rprLocalID FROM remotePrinters' . self::LINK . ' FOR UPDATE', $key)[0] ?? [];
        $current = (int)($row['rprLocalID'] ?? 0);
        // First, so that the answer does not tell the ID of a hidden printer.
        if ($current) {
            self::checkLocal($current);
        }
        if ($current !== $expected) {
            throw new \RuntimeException(_('The local printer of this row changed. Nothing was saved. Reload the list and try again.'), 409);
        }
        return $current;
    }

    /** One audit row, in the transaction of the change. No path and no address goes in the text. */
    private static function audit(int $peer, string $action, string $text): void
    {
        $name = (string)(RemotePull::rows('SELECT rsName FROM remoteServers WHERE rsID=?', [$peer])[0]['rsName'] ?? '');
        if (!Audit::recordAside([
            'type' => 'remote.printer.' . $action, 'subjectType' => 'remoteserver', 'subjectID' => $peer,
            'subjectLabel' => $name, 'permission' => 'remoteserver.edit', 'outcome' => Audit::ALLOWED,
            'affectedCount' => 1, 'renderable' => 1, 'text' => $text,
        ])) {
            throw new \RuntimeException(_('The change could not be written to the audit log. Nothing was saved. Try again.'), 500);
        }
    }

    /**
     * Refuses a local printer that does not exist, or that the user may not
     * see. Locks its row, inside the transaction.
     *
     * @param int $id The local printer.
     *
     * @throws \RuntimeException 404
     *
     * @return void
     */
    private static function checkLocal(int $id): void
    {
        if (!Authorization::objectInScope('printer', $id)
            || !RemotePull::rows('SELECT pID FROM printers WHERE pID=? LOCK IN SHARE MODE', [$id])) {
            throw new \RuntimeException(_('The local printer does not exist, or you may not see it. Reload the list and choose another one.'), 404);
        }
    }

    /**
     * Makes a local printer, inside the transaction, with the rules of the
     * printer page.
     *
     * @param array $fields The fields of the printer, by their model names.
     *
     * @throws \Exception 400 for a bad field, 409 for a name that exists.
     *
     * @return int its ID
     */
    private static function createLocal(array $fields): int
    {
        $printer = new Printer();
        $lengths = [
            'name' => [250, _('Printer Name')], 'description' => [1024, _('Printer Description')], 'config' => [10, _('Printer Type')],
            'ip' => [255, _('Printer IP')], 'port' => [255, _('Printer Port')], 'model' => [250, _('Printer Model')],
            'file' => [4096, _('Printer INF File')], 'configFile' => [255, _('Printer Configuration File')], 'uri' => [1024, _('Device URI')],
        ];
        foreach ($lengths as $field => [$limit, $label]) {
            $value = $fields[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $limit || strpos($value, "\0") !== false) {
                throw new \InvalidArgumentException(
                    sprintf(_('The value of "%1$s" is not valid. Enter text of %2$d characters or fewer.'), $label, $limit),
                    400
                );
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
            throw new \RuntimeException(_('A local printer with this name exists already. Map to it, or enter another name.'), 409, $error);
        }
        return (int)$printer->get('id');
    }
}
