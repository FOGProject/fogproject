<?php
/**
 * Apply the source-owned Remote FOG export to this server.
 *
 * PHP version 7.4+
 *
 * @category Service
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Base\SmbiosIdentity;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MACAddressAssociation;
use FOG\Items\RemoteImage;
use FOG\Items\Setting;
use FOG\Items\Site;
use FOG\Items\StorageNode;
use FOG\Router\RouteRead;
use FOG\Router\V2PeerExport;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;

/** A bounded read followed by a single destination transaction. */
final class RemoteApply extends FOGBase
{
    const MAX_ROWS = 100000;
    const PAGE_SIZE = 100;
    /** Seconds the whole read of a source may take. */
    const FETCH_SECONDS = 600;
    const INVENTORY_CLOCK_SKEW = 300;

    /**
     * Read every collection before opening a destination write transaction.
     * The supplied reader uses the existing confirmed TLS pin and saved token.
     *
     * A record this server cannot store is left out of the collections and
     * put in `refused` with its bad fields. It never stops the others.
     *
     * @return array Server ID, complete collections and refused records, keyed by source ID.
     */
    public static function fetch(
        callable $read,
        string $expected = '',
        int $seconds = self::FETCH_SECONDS,
        bool $requestImages = false,
        bool $requestSettings = false
    ): array {
        $deadline = microtime(true) + $seconds;
        $collections = [];
        $refused = [];
        $server = $expected;
        $bytes = 0;
        $observations = false;
        $images = false;
        $settings = false;
        foreach (array_keys(V2PeerExport::KEYS) as $type) {
            $cursor = '';
            $rows = [];
            $count = 0;
            $total = null;
            $last = 0;
            $cursors = [];
            do {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException(
                        _('The source took too long to send its export. Nothing was applied.'),
                        504
                    );
                }
                $path = '/api/v2' . V2PeerExport::pathOf($type) . '?limit=' . self::PAGE_SIZE
                    . ('inventory' === $type && $observations ? '&observations=1' : '')
                    . ('host' === $type && $images ? '&imageAssignments=1' : '')
                    . ('host' === $type && $settings ? '&hostSettings=1' : '')
                    . ('' === $cursor ? '' : '&cursor=' . rawurlencode($cursor));
                $body = $read($path);
                $bytes += strlen($body);
                $page = json_decode($body, true);
                $id = $page['serverId'] ?? null;
                if ($bytes > 64 * 1024 * 1024 || !is_string($id) || !self::serverId($id)
                    || V2PeerExport::VERSION !== ($page['version'] ?? null)
                    || !is_array($page['data'] ?? null)
                    || !is_int($page['page']['total'] ?? null)
                    || $page['page']['total'] < 0 || $page['page']['total'] > self::MAX_ROWS
                    || count($page['data']) > self::PAGE_SIZE
                    || count($page['data']) !== ($page['page']['returned'] ?? null)
                    || !array_key_exists('nextCursor', $page['page'])
                ) {
                    throw self::invalid();
                }
                if ('' !== $server && $server !== $id) {
                    throw new \RuntimeException(_('The remote server ID changed. Apply stopped.'), 409);
                }
                $server = $id;
                if ('host' === $type && '' === $cursor) {
                    // An older exporter rejects unknown query parameters, so
                    // ask only for what the first page advertises. One second
                    // read asks for all of it.
                    $again = false;
                    if ($requestImages && !$images && ($page['imageAssignments'] ?? null) === 1) {
                        $images = $again = true;
                    }
                    if ($requestSettings && !$settings && ($page['hostSettings'] ?? null) === 1) {
                        $settings = $again = true;
                    }
                    if ($again) {
                        continue;
                    }
                }
                if ('host' === $type && (($images && ($page['imageAssignments'] ?? null) !== 1)
                    || ($settings && ($page['hostSettings'] ?? null) !== 1))
                ) {
                    throw self::invalid();
                }
                if ('host' === $type && '' === $cursor && ($page['inventoryObservations'] ?? null) === 1) {
                    $observations = V2PeerExport::hasObservations();
                }
                if ('inventory' === $type && $observations && ($page['inventoryObservations'] ?? null) !== 1) {
                    throw self::invalid();
                }
                $total = $total ?? $page['page']['total'];
                if ($total !== $page['page']['total']) {
                    throw self::invalid();
                }
                foreach ($page['data'] as $row) {
                    if (!is_array($row) || !is_int($row['id'] ?? null) || $row['id'] <= $last
                        || $row['id'] > 2147483647 || $count >= $total
                    ) {
                        throw self::invalid();
                    }
                    $last = $row['id'];
                    ++$count;
                    [$record, $bad] = 'inventory' === $type && $observations
                        ? self::validateObservation($row, $server)
                        : self::validate($type, $row, $server);
                    if ('host' === $type && $images && array_key_exists('imageAssignment', $row)) {
                        $reference = $row['imageAssignment'];
                        if (null !== $reference && (!is_array($reference)
                            || !is_int($reference['id'] ?? null) || $reference['id'] < 1 || $reference['id'] > 2147483647
                            || !is_int($reference['generation'] ?? null) || $reference['generation'] < 0
                            || $reference['generation'] > 2147483647)
                        ) {
                            throw self::invalid();
                        }
                        // A newer source can send more (ADR 0050).
                        $record['imageAssignment'] = null === $reference
                            ? null
                            : ['id' => $reference['id'], 'generation' => $reference['generation']];
                    }
                    if ('host' === $type && $settings) {
                        $record['settings'] = self::validateSettings($row['settings'] ?? null);
                    }
                    if ($bad) {
                        $refused[$type][$last] = ['fields' => $bad, 'row' => $record];
                    } else {
                        $rows[$last] = $record;
                    }
                }
                $cursor = $page['page']['nextCursor'];
                if (null !== $cursor) {
                    if (!is_string($cursor) || '' === $cursor || strlen($cursor) > 2048
                        || isset($cursors[$cursor]) || !$page['data']
                    ) {
                        throw self::invalid();
                    }
                    $cursors[$cursor] = true;
                }
            } while (null !== $cursor);
            if ($total !== $count) {
                throw self::invalid();
            }
            $collections[$type] = $rows;
        }
        return ['serverId' => $server, 'collections' => $collections, 'refused' => $refused]
            + ($observations ? ['inventoryObservations' => true] : [])
            + ($images ? ['imageAssignments' => true] : [])
            + ($requestImages && !$images ? ['imageAssignmentsUnsupported' => true] : [])
            + ($requestSettings && !$settings ? ['hostSettingsUnsupported' => true] : []);
    }

    /**
     * Check the deployment settings of one host, field by field. A bad or
     * missing field never stops the others. A field that is not known here is
     * not read (ADR 0050), so no credential can arrive by this object.
     *
     * @param mixed $settings The object as the source sent it.
     *
     * @return array The good `values` by wire name, and the names of the `bad` fields.
     */
    private static function validateSettings($settings): array
    {
        $columns = V2PeerExport::hostSettingsColumns();
        $values = [];
        $bad = [];
        foreach (V2PeerExport::hostSettingsFields() as $field => $key) {
            $value = is_array($settings) ? $settings[$field] ?? null : null;
            // save() trims, and the baseline must hold what it stores.
            if (is_string($value)) {
                $value = trim($value);
            }
            // A control character, such as a line break, would add a line to the boot script.
            $valid = is_string($value) && 0 === preg_match('/\p{Cc}/u', $value)
                && self::storableText($value, self::columnType('hosts', $columns[$field]));
            if ($valid && '' !== $value && in_array($key, ['biosexit', 'efiexit'], true)) {
                $valid = in_array($value, Setting::EXIT_TYPES, true);
            }
            // These two go into the kernel line as they are. iPXE starts a new
            // command at these words, ends the line at a comment, and joins the
            // next line to one that ends in a backslash. The boot menu also
            // prints them without the characters & | $ { }, so `;&` is a `;` there.
            if ($valid && in_array($key, ['kernelArgs', 'kernelDevice'], true)) {
                foreach (explode(' ', $value . ' ' . preg_replace('/[&|${}]/', '', $value)) as $word) {
                    if (in_array($word, ['&&', '||', ';'], true) || '#' === substr($word, 0, 1)
                        || '\\' === substr($word, -1)
                    ) {
                        $valid = false;
                        break;
                    }
                }
            }
            if ($valid) {
                $values[$field] = $value;
            } else {
                $bad[] = $field;
            }
        }
        return ['values' => $values, 'bad' => $bad];
    }

    /**
     * Whether this is a well-formed export identity of a FOG server.
     *
     * @param string $id The value.
     *
     * @return bool
     */
    public static function serverId(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{32}$/D', $id);
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException(_('The source returned an invalid or incomplete export.'), 502);
    }

    /**
     * Check one row of the observation representation. The hardware values
     * come out beside the host reference, by the names validate() gives them.
     *
     * @param array  $row    The row as the source sent it.
     * @param string $server The server ID of the source.
     *
     * @throws \RuntimeException 502 when another server collected the row.
     *
     * @return array The record, and the names of the fields this server cannot store.
     */
    private static function validateObservation(array $row, string $server): array
    {
        if ($server !== ($row['observerServerId'] ?? null)) {
            throw self::invalid();
        }
        $host = $row['host'] ?? null;
        if (!is_array($host) || ($host['type'] ?? null) !== 'host'
            || !is_string($host['serverId'] ?? null) || !self::serverId($host['serverId'])
            || !is_int($host['id'] ?? null) || $host['id'] < 1 || $host['id'] > 2147483647
        ) {
            return [[], ['host']];
        }
        $bad = [];
        $stamp = $row[V2PeerExport::COLLECTED] ?? null;
        if (!self::storableTime($stamp)) {
            $bad[] = V2PeerExport::COLLECTED;
        }
        $hardware = $row['hardware'] ?? null;
        $fields = V2PeerExport::hardwareFields();
        if (is_array($hardware)) {
            // A newer source can send a field that this server does not have
            // (ADR 0050). It is not stored.
            $hardware = array_intersect_key($hardware, $fields);
        }
        if (!is_array($hardware) || !$hardware) {
            $bad[] = 'hardware';
        } else {
            foreach ($hardware as $field => $value) {
                if (!is_string($value)
                    || !self::storableText($value, self::columnType('inventory', $fields[$field]))
                ) {
                    $bad[] = 'hardware';
                    break;
                }
            }
        }
        return [
            ['host' => $host, V2PeerExport::COLLECTED => $stamp] + (!$bad ? $hardware : []),
            $bad,
        ];
    }

    /** @return array The record, and the names of the fields this server cannot store. */
    private static function validate(string $type, array $row, string $server): array
    {
        $out = [];
        $bad = [];
        if ('groupassociation' === $type) {
            if ($server !== ($row['ownerServerId'] ?? null)) {
                throw self::invalid();
            }
            foreach (['group', 'host'] as $end) {
                $ref = $row[$end] ?? [];
                if (!is_array($ref) || $end !== ($ref['type'] ?? null) || !is_int($ref['id'] ?? null)
                    || $ref['id'] < 1 || $ref['id'] > 2147483647 || !is_string($ref['serverId'] ?? null)
                    || !self::serverId($ref['serverId'])
                ) {
                    $bad[] = $end;
                    continue;
                }
                $out[$end] = ['serverId' => $ref['serverId'], 'type' => $end, 'id' => $ref['id']];
            }
            return [$out, $bad];
        }
        $table = RouteRead::_classVars($type)['databaseTable'];
        foreach (V2PeerExport::fields($type) as $field => $column) {
            $value = $row[$field] ?? null;
            if (in_array($field, V2PeerExport::INTEGER_FIELDS, true)) {
                $valid = is_int($value) && $value > 0 && $value <= 2147483647;
            } elseif (in_array($field, V2PeerExport::BOOLEAN_FIELDS, true)) {
                $valid = is_bool($value);
            } elseif (V2PeerExport::COLLECTED === $field) {
                $valid = array_key_exists($field, $row) && (null === $value || self::storableTime($value));
            } else {
                $valid = is_string($value) && self::storableText($value, self::columnType($table, $column));
            }
            // save() trims a name, so an untrimmed one is not the name it checks.
            if ($valid && 'name' === $field) {
                $valid = '' !== $value && trim($value) === $value
                    && ('host' !== $type || 1 === preg_match(Host::NAME_PATTERN . 'D', $value));
            } elseif ($valid && 'mac' === $field) {
                $value = strtolower($value);
                $valid = 1 === preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D', $value);
            }
            if (!$valid) {
                $bad[] = $field;
            } elseif ('id' !== $field) {
                $out[$field] = $value;
            }
        }
        if (!$bad && 'macaddressassociation' === $type && $out['primary'] && $out['pending']) {
            $bad = ['primary', 'pending'];
        }
        return [$out, $bad];
    }

    /** @return bool Whether the text fits the column. Its character set is utf8mb3. */
    private static function storableText(string $value, string $type): bool
    {
        return 0 === preg_match('/[\x{10000}-\x{10FFFF}]/u', $value)
            && (1 !== preg_match('/char\((\d+)\)/', $type, $size) || mb_strlen($value, 'UTF-8') <= (int)$size[1]);
    }

    /** @return bool Whether the value is a UTC time that a timestamp column holds, at most one day ahead. */
    private static function storableTime($value): bool
    {
        if (!is_string($value) || 1 !== preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $value)) {
            return false;
        }
        $time = (int)strtotime($value);
        return gmdate('Y-m-d\TH:i:s\Z', $time) === $value && $time >= 86400 && $time <= time() + 86400;
    }

    private static function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::$DB->link()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function expected(int $remote): string
    {
        return (string)self::query('SELECT rapServerID FROM remoteApplyPeers WHERE rapRemoteID = ?', [$remote])
            ->fetchColumn();
    }

    /**
     * Compare or bind one existing host. Comparison changes no rows.
     * The preview fingerprint requires the same evidence at confirmation.
     */
    public static function existingHost(
        int $remote,
        array $snapshot,
        int $source,
        int $host,
        callable $lockPair,
        string $review = '',
        bool $acknowledged = false
    ): array {
        self::authorize('remoteserver', 'edit');
        self::authorize('host', 'edit', $host);
        if (NodeWrites::active() || $host < 1 || $source < 1) {
            throw new \RuntimeException(_('The host binding is unavailable.'), 400);
        }
        return self::$DB->transaction(static function () use ($remote, $snapshot, $source, $host, $lockPair, $review, $acknowledged) {
            $pin = $lockPair();
            $server = $snapshot['serverId'];
            $peer = self::query(
                'SELECT rapPin FROM remoteApplyPeers WHERE rapServerID = ? AND rapRemoteID = ? FOR UPDATE',
                [$server, $remote]
            )->fetchColumn();
            if ('' === $pin || $pin !== $peer) {
                throw new \RuntimeException(_('Apply a verified export from this pairing before binding a host.'), 409);
            }
            self::authorize('host', 'edit', $host);
            // A temporary firmware host is not a computer an admin manages, so it is never a match.
            $regular = Host::regularHostWhere('hostID');
            $local = self::query('SELECT hostName,hostExportOrigin,hostPending FROM hosts WHERE hostID = ?'
                . ($regular ? " AND $regular" : '') . ' FOR UPDATE', [$host])
                ->fetch(\PDO::FETCH_ASSOC);
            $row = $snapshot['collections']['host'][$source] ?? null;
            if (!$local || !$row) {
                throw new \RuntimeException(_('The selected host is outside the visible export or destination scope.'), 404);
            }
            if ((int)$local['hostPending'] === 1) {
                throw new \RuntimeException(_('Approve the pending host before you bind it.'), 409);
            }
            $bound = self::liveBinding($server, 'host', $source);
            $owner = self::query("SELECT raoServerID,raoSourceID FROM remoteApplyObjects
                WHERE raoType = 'host' AND raoLocalID = ? FOR UPDATE", [$host])->fetch(\PDO::FETCH_ASSOC);
            if (($bound && (int)$bound['raoLocalID'] !== $host)
                || ($owner && ($owner['raoServerID'] !== $server || (int)$owner['raoSourceID'] !== $source))
            ) {
                throw new \RuntimeException(_('One of the selected hosts already has another binding.'), 409);
            }
            $already = $bound && 'imported' === $local['hostExportOrigin'];
            try {
                foreach ($snapshot['refused']['macaddressassociation'] ?? [] as $refused) {
                    if (($refused['row']['hostId'] ?? null) === $source) {
                        throw new \RuntimeException(_('The selected source host has an invalid MAC record.'), 409);
                    }
                }
                [$comparison, $shared] = self::hostEvidence($snapshot['collections'], $server, $source, $host, $row['name'], $local['hostName']);
            } catch (\RuntimeException $e) {
                // The MACs can change after the bind. The refusal then still says that the pair is bound.
                if ($already && 409 === $e->getCode()) {
                    throw new \RuntimeException(sprintf(_('These hosts are bound to each other already. %s'), $e->getMessage()), 409, $e);
                }
                throw $e;
            }
            $lastChange = self::query("SELECT MAX(acID) FROM auditChange
                WHERE acSubjectType='host' AND acSubjectID=? AND acField='remoteBinding'", [$host])->fetchColumn();
            $comparison['review'] = hash('sha256', json_encode(
                [$remote, $server, $pin, $source, $host, $lastChange, $comparison, $shared],
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            ));
            // Not a part of the fingerprint: there is nothing left to confirm.
            $comparison['bound'] = $already;
            if ('' === $review || $already) {
                return $comparison;
            }
            if (!hash_equals($comparison['review'], $review) || ($comparison['warning'] && !$acknowledged)) {
                throw new \RuntimeException(_('Review the two hosts again and acknowledge any identity warning.'), 409);
            }
            if (!$bound && self::binding($server, 'host', $source)) {
                self::forgetDeleted($server, $source, $snapshot['collections']);
            }
            foreach ($shared as $sourceMac => [$localMac, $from, $to]) {
                $macBinding = self::liveBinding($server, 'macaddressassociation', $sourceMac);
                $macOwner = self::query("SELECT raoServerID,raoSourceID FROM remoteApplyObjects
                    WHERE raoType='macaddressassociation' AND raoLocalID=? FOR UPDATE", [$localMac])->fetch(\PDO::FETCH_ASSOC);
                if (($macBinding && (int)$macBinding['raoLocalID'] !== $localMac)
                    || ($macOwner && ($macOwner['raoServerID'] !== $server || (int)$macOwner['raoSourceID'] !== $sourceMac))
                ) {
                    throw new \RuntimeException(_('A matching MAC address already has another binding.'), 409);
                }
                self::record($server, 'macaddressassociation', $sourceMac, $localMac, $from, array_intersect_assoc($from, $to));
            }
            self::record($server, 'host', $source, $host, $row, $row['name'] === $local['hostName'] ? $row : []);
            self::query("UPDATE hosts SET hostExportOrigin = 'imported' WHERE hostID = ?", [$host]);
            self::auditHostBinding($host, $local['hostName'], $remote, $server, $source, $local['hostExportOrigin'], 'imported');
            return $comparison;
        });
    }

    /**
     * Whether an export row belongs to this host of the source. A row names
     * its host by hostId, or by a reference that has the owning server too.
     */
    private static function ofHost(array $row, string $server, int $source): bool
    {
        return isset($row['host'])
            ? $server === $row['host']['serverId'] && $source === $row['host']['id']
            : $source === $row['hostId'];
    }

    private static function hostEvidence(array $data, string $server, int $source, int $host, string $sourceName, string $localName): array
    {
        $localMacs = [];
        foreach (self::query('SELECT hmID,hmMAC,hmPrimary,hmPending FROM hostMAC WHERE hmHostID=? ORDER BY hmID FOR UPDATE', [$host])
            ->fetchAll(\PDO::FETCH_ASSOC) as $item) {
            $mac = strtolower($item['hmMAC']);
            $localMacs[$mac][] = [(int)$item['hmID'], ['mac' => $mac, 'primary' => (bool)$item['hmPrimary'], 'pending' => (bool)$item['hmPending']]];
        }
        $sourceMacs = [];
        $shared = [];
        $confirmed = false;
        foreach ($data['macaddressassociation'] as $id => $row) {
            if ($row['hostId'] !== $source) {
                continue;
            }
            unset($row['hostId']);
            $mac = $row['mac'];
            $regular = Host::regularHostWhere('h.hostID') ?? '1';
            $other = self::query('SELECT h.hostID,h.hostName,(' . $regular . ') AS regular FROM hostMAC m JOIN hosts h ON h.hostID=m.hmHostID
                WHERE m.hmMAC=? AND m.hmHostID<>? LIMIT 1 FOR UPDATE', [$mac, $host])->fetch(\PDO::FETCH_ASSOC);
            if ($other) {
                throw new \RuntimeException($other['regular'] && self::allows('host', 'view', (int)$other['hostID'])
                    ? sprintf(_('A source MAC address belongs to another host: %s.'), $other['hostName'])
                    : _('A source MAC address belongs to another host.'), 409);
            }
            if (isset($sourceMacs[$mac]) || count($localMacs[$mac] ?? []) > 1) {
                throw new \RuntimeException(_('A MAC address appears more than once for the selected host.'), 409);
            }
            $sourceMacs[$mac] = $row;
            if (isset($localMacs[$mac])) {
                [$localId, $values] = $localMacs[$mac][0];
                $shared[$id] = [$localId, $row, $values];
                // Any computer can report an address. It proves nothing before an admin approves it.
                $confirmed = $confirmed || (!$row['pending'] && !$values['pending']);
            }
        }
        if (!$confirmed) {
            throw new \RuntimeException(_('The two hosts must share at least one approved MAC address.'), 409);
        }
        $remoteInventory = [];
        foreach ($data['inventory'] as $observation) {
            if (self::ofHost($observation, $server, $source)) {
                $remoteInventory = $observation;
                break;
            }
        }
        $fields = array_flip(V2PeerExport::fields('inventory'));
        $inventory = self::query('SELECT iSystemUUID,iSysserial FROM inventory WHERE iHostID=? FOR UPDATE', [$host])
            ->fetch(\PDO::FETCH_ASSOC) ?: [];
        $sourceUuid = (string)($remoteInventory[$fields['iSystemUUID']] ?? '');
        $sourceSerial = (string)($remoteInventory[$fields['iSysserial']] ?? '');
        $localUuid = (string)($inventory['iSystemUUID'] ?? '');
        $localSerial = (string)($inventory['iSysserial'] ?? '');
        // Either server can hold the HTML-escaped form of an earlier version
        // (#4546), and same() escapes only its second value (#4567).
        $sameSerial = SmbiosIdentity::same($sourceSerial, $localSerial) || SmbiosIdentity::same($localSerial, $sourceSerial);
        return [[
            'source' => ['name' => $sourceName, 'macs' => array_keys($sourceMacs), 'uuid' => $sourceUuid, 'serial' => $sourceSerial],
            'local' => ['name' => $localName, 'macs' => array_keys($localMacs), 'uuid' => $localUuid, 'serial' => $localSerial],
            'warning' => strcasecmp(trim($sourceUuid), trim($localUuid)) !== 0 || !$sameSerial,
        ], $shared];
    }

    /** Release the selected host without contacting its source. Use zero for a deleted pairing. */
    public static function releaseHost(int $remote, int $host, ?callable $lockPair = null): void
    {
        self::authorize('remoteserver', 'edit');
        self::authorize('host', 'edit', $host);
        if (NodeWrites::active() || $host < 1) {
            throw new \RuntimeException(_('The host binding is unavailable.'), 400);
        }
        self::$DB->transaction(static function () use ($remote, $host, $lockPair): void {
            if (null !== $lockPair) {
                $lockPair();
            }
            self::authorize('host', 'edit', $host);
            $local = self::query('SELECT hostName,hostExportOrigin FROM hosts WHERE hostID=? FOR UPDATE', [$host])->fetch(\PDO::FETCH_ASSOC);
            $binding = self::query("SELECT raoServerID,raoSourceID,rapRemoteID FROM remoteApplyObjects
                LEFT JOIN remoteApplyPeers ON rapServerID=raoServerID
                WHERE raoType='host' AND raoLocalID=? FOR UPDATE", [$host])->fetch(\PDO::FETCH_ASSOC);
            if (!$local || !$binding || 'imported' !== $local['hostExportOrigin'] || $remote !== (int)$binding['rapRemoteID']) {
                throw new \RuntimeException(0 === $remote ? _('This host has no binding without a pairing.')
                    : _('This host has no binding to the selected source.'), 409);
            }
            $server = $binding['raoServerID'];
            self::query("DELETE FROM remoteApplyObjects WHERE raoServerID=? AND (
                (raoType='host' AND raoLocalID=?) OR
                (raoType='macaddressassociation' AND raoLocalID IN (SELECT hmID FROM hostMAC WHERE hmHostID=?)) OR
                (raoType='inventory' AND raoLocalID IN (SELECT iID FROM inventory WHERE iHostID=?)))", [$server, $host, $host, $host]);
            self::query("UPDATE hosts SET hostExportOrigin='local' WHERE hostID=?", [$host]);
            self::auditHostBinding($host, $local['hostName'], $remote, $server, (int)$binding['raoSourceID'], 'imported', 'local');
        });
    }

    private static function auditHostBinding(
        int $host,
        string $name,
        int $remote,
        string $server,
        int $source,
        string $before,
        string $after
    ): void {
        $binding = $remote > 0 ? "$remote/$server/$source" : "$server/$source";
        $adding = 'imported' === $after;
        // A row of its own: the header of the request names the page and the source server.
        $audit = Audit::recordAside(['type' => $adding ? Audit::REMOTE_HOST_BIND : Audit::REMOTE_HOST_RELEASE,
            'subjectType' => 'host', 'subjectID' => $host, 'subjectLabel' => $name,
            'permission' => 'host.edit', 'renderable' => 1]);
        if (2 !== Audit::changes($audit, 'host', $host, [
            'exportOrigin' => [$before, $after],
            'remoteBinding' => [$adding ? '' : $binding, $adding ? $binding : ''],
        ], $name)) {
            throw new \RuntimeException(_('The host binding change could not be audited.'));
        }
    }

    /**
     * Apply validates authorization with the actual operation and rolls back
     * all changes when a write or destination site check is refused.
     *
     * The bindings belong to a server ID, and a server ID is not a secret. So
     * the ID is kept with the certificate pin it came with. A pairing with
     * another pin gets those bindings only when $confirmed names the ID.
     *
     * @param callable $lockPair Locks the pairing and returns its confirmed pin.
     *
     * @return array Counts and source IDs requiring operator review, or only
     *               `confirm` with the server ID when nothing was applied.
     */
    public static function apply(
        int $remote,
        array $snapshot,
        int $site,
        callable $lockPair,
        string $confirmed = '',
        ?array $selection = null,
        ?callable $finished = null
    ): array {
        self::authorize('remoteserver', 'edit');
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Apply must run on the main server.'), 403);
        }
        return self::$DB->transaction(static function () use ($remote, $snapshot, $site, $lockPair, $confirmed, $selection, $finished) {
            $pin = (string)$lockPair();
            $server = $snapshot['serverId'];
            $expected = self::expected($remote);
            $localServer = (string)self::query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1')->fetchColumn();
            if (('' !== $expected && $expected !== $server) || $server === $localServer
            ) {
                throw new \RuntimeException(_('The remote server ID changed or belongs to this server.'), 409);
            }
            $peer = self::query('SELECT rapRemoteID, rapPin FROM remoteApplyPeers WHERE rapServerID = ? FOR UPDATE', [$server])
                ->fetch(\PDO::FETCH_ASSOC) ?: ['rapRemoteID' => null, 'rapPin' => ''];
            if (null !== $peer['rapRemoteID'] && $remote !== (int)$peer['rapRemoteID']) {
                throw new \RuntimeException(_('This server ID already belongs to another pairing.'), 409);
            }
            $changed = ('' === $pin || $pin !== $peer['rapPin'])
                && false !== self::query('SELECT 1 FROM remoteApplyObjects WHERE raoServerID = ? LIMIT 1', [$server])->fetchColumn();
            if ($changed && $confirmed !== $server) {
                return ['confirm' => $server];
            }
            self::query(
                'INSERT INTO remoteApplyPeers (rapServerID, rapRemoteID, rapPin) VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE rapRemoteID = VALUES(rapRemoteID), rapPin = VALUES(rapPin)',
                [$server, $remote, $pin]
            );
            $summary = ['confirmed' => $changed, 'created' => 0, 'updated' => 0, 'conflicts' => [], 'pending' => [], 'missing' => [], 'unshared' => 0]
                // Present only when the option was on and the source cannot share assignments.
                + (empty($snapshot['imageAssignmentsUnsupported']) ? [] : ['imageAssignmentsUnsupported' => true])
                + (empty($snapshot['hostSettingsUnsupported']) ? [] : ['hostSettingsUnsupported' => true]);
            $data = $snapshot['collections'];
            $refused = $snapshot['refused'] ?? [];
            $export = [];
            foreach ($data as $type => $rows) {
                $export[$type] = $rows + ($refused[$type] ?? []);
            }
            $filtered = null !== $selection && (!$selection['hosts'] || !$selection['groups'] || $selection['groupIds']);
            if ($filtered) {
                [$data, $refused] = self::select($data, $refused, $server, $selection);
            }
            foreach ($refused as $type => $rows) {
                foreach ($rows as $id => $bad) {
                    self::conflict($summary, $server, $type, $id, $bad['row'], $bad['fields']);
                }
            }
            // The boot files of this server by type, read once in this run.
            $bootFiles = [];
            $macs = [];
            $owners = [];
            foreach ($data['macaddressassociation'] as $id => $row) {
                if (isset($owners[$row['mac']])) {
                    self::conflict($summary, $server, 'macaddressassociation', $id, $row, ['mac']);
                    continue;
                }
                $owners[$row['mac']] = true;
                $macs[$row['hostId']][$id] = $row;
            }
            foreach (['group', 'host'] as $type) {
                foreach ($data[$type] as $id => $row) {
                    // $macs has the source host ID as its key. A group with the same number has no MAC.
                    self::object(
                        $server,
                        $type,
                        $id,
                        $row,
                        'host' === $type ? $macs[$id] ?? [] : [],
                        $site,
                        $export,
                        $summary,
                        !empty($snapshot['imageAssignments']) ? $remote : 0,
                        $bootFiles
                    );
                }
            }
            foreach ($data['inventory'] as $id => $row) {
                self::inventory($server, $id, $row, $export, $summary, $localServer);
            }
            $links = [];
            foreach ($data['groupassociation'] as $id => $row) {
                self::membership($server, $id, $row, $export, $summary, $links);
            }
            self::link($server, $links, $summary);
            if (!$filtered) {
                $visibilityChanges = self::markMissing($server, $export, $summary, !empty($snapshot['inventoryObservations']));
            } else {
                $visibilityChanges = 0;
            }
            if (null !== $finished) {
                $finished($summary, $server, $visibilityChanges);
            }
            return $summary;
        });
    }

    /**
     * Select only the rows to write, and the refused rows to report. The
     * original visible IDs remain available to the Apply service for
     * rebinding and conflict checks.
     *
     * @return array[] The rows, and the refused rows, of the selection.
     */
    public static function select(array $data, array $refused, string $server, array $selection): array
    {
        $refused += array_fill_keys(array_keys($data), []);
        $groups = array_fill_keys($selection['groupIds'], true);
        // A group that this server cannot store is still visible.
        if (array_diff_key($groups, $data['group'], $refused['group'])) {
            throw new \RuntimeException(_('A selected group is no longer visible in the source export.'), 410);
        }
        if ($groups) {
            $hosts = [];
            $hostRefs = [];
            $data['groupassociation'] = array_filter(
                $data['groupassociation'],
                static function (array $row) use ($server, $groups, &$hosts, &$hostRefs): bool {
                    if ($row['group']['serverId'] !== $server || !isset($groups[$row['group']['id']])) {
                        return false;
                    }
                    if ($row['host']['serverId'] === $server) {
                        $hosts[$row['host']['id']] = true;
                    }
                    $hostRefs[$row['host']['serverId']][$row['host']['id']] = true;
                    return true;
                }
            );
            $refused['groupassociation'] = array_filter(
                $refused['groupassociation'],
                static fn (array $bad): bool => isset($groups[$bad['row']['group']['id'] ?? 0])
                    && $bad['row']['group']['serverId'] === $server
            );
            foreach (['host' => $hosts, 'group' => $groups] as $type => $ids) {
                $data[$type] = array_intersect_key($data[$type], $ids);
                $refused[$type] = array_intersect_key($refused[$type], $ids);
            }
            foreach (['macaddressassociation', 'inventory'] as $type) {
                $selectedHost = static fn (array $row): bool => isset($row['host'])
                    ? isset($hostRefs[$row['host']['serverId']][$row['host']['id']])
                    : isset($hosts[$row['hostId'] ?? 0]);
                $data[$type] = array_filter($data[$type], $selectedHost);
                $refused[$type] = array_filter(
                    $refused[$type],
                    static fn (array $bad): bool => $selectedHost($bad['row'])
                );
            }
        }
        $drop = array_merge(
            $selection['hosts'] ? [] : ['host', 'macaddressassociation', 'inventory', 'groupassociation'],
            $selection['groups'] ? [] : ['group', 'groupassociation']
        );
        foreach ($drop as $type) {
            $data[$type] = $refused[$type] = [];
        }
        return [$data, $refused];
    }

    /**
     * Check whether this user may configure the configured write classes and site.
     *
     * @param bool $audit Record a refusal. A page view and the worker do not:
     *                    a page view asks nothing, and the worker writes its
     *                    own row when it pauses.
     */
    public static function schedulePermissions(array $config, bool $audit = false): void
    {
        $needed = ['remoteserver.edit'];
        if (!empty($config['imageAssignments'])) {
            $needed[] = 'host.edit';
            $needed[] = 'image.view';
        }
        if (!empty($config['snapinAssignments'])) {
            $needed[] = 'host.edit';
            $needed[] = 'snapin.view';
        }
        if (!empty($config['printerAssignments'])) {
            $needed[] = 'host.edit';
            $needed[] = 'printer.view';
        }
        if (!empty($config['hostSettings'])) {
            $needed[] = 'host.edit';
        }
        foreach (['host' => $config['hosts'], 'group' => $config['groups']] as $type => $enabled) {
            if ($enabled) {
                $needed[] = Authorization::can("$type.create") ? "$type.create" : "$type.edit";
            }
        }
        foreach (array_unique($needed) as $permission) {
            if ($audit ? Authorization::refuses($permission) : !Authorization::can($permission)) {
                throw new \RuntimeException(_('You do not have permission to apply these records.'), 403);
            }
            if ($config['site'] > 0 && !in_array($permission, ['remoteserver.edit', 'image.view', 'snapin.view', 'printer.view'], true)) {
                if ($audit) {
                    Site::assertCanManage([$config['site']], $permission);
                } elseif (!Site::mayManage($config['site'])) {
                    throw new \RuntimeException(_('Choose a destination site that you can manage.'), 403);
                }
                if (!(new Site($config['site']))->isValid()) {
                    throw new \RuntimeException(_('The selected site no longer exists.'), 403);
                }
            }
        }
    }

    private static function allows(string $type, string $action, int $id = 0): bool
    {
        return Authorization::can("$type.$action") && ($id < 1 || Authorization::objectInScope($type, $id));
    }

    private static function authorize(string $type, string $action, int $id = 0): void
    {
        // refuses() records the refusal. allows() only asks, so it does not.
        if (Authorization::refuses("$type.$action") || !self::allows($type, $action, $id)) {
            throw new \RuntimeException(_('You do not have permission to apply these records.'), 403);
        }
    }

    /** @return int The site of a new record, by the rule of Pull group. 0 is no site. */
    private static function site(string $type, int $site): int
    {
        if ($site < 1) {
            try {
                return Site::importDefaultSite("$type.create");
            } catch (\Exception $e) {
                // Its text is about the site column of an import file.
                if (403 !== (int)$e->getCode()) {
                    throw $e;
                }
                throw new \RuntimeException(_('Choose a destination site that you can manage.'), 403, $e);
            }
        }
        Site::assertCanManage([$site], "$type.create");
        if (!(new Site($site))->isValid()) {
            throw new \RuntimeException(_('The selected site no longer exists.'), 400);
        }
        return $site;
    }

    private static function binding(string $server, string $type, int $id): array
    {
        return self::query(
            'SELECT * FROM remoteApplyObjects WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ? FOR UPDATE',
            [$server, $type, $id]
        )->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * The binding of a source host or MAC, or nothing when its local row was
     * deleted. An explicit bind then replaces it. Apply still reports it.
     *
     * @return array
     */
    private static function liveBinding(string $server, string $type, int $id): array
    {
        $binding = self::binding($server, $type, $id);
        [$table, $key] = [
            'host' => ['hosts', 'hostID'],
            'macaddressassociation' => ['hostMAC', 'hmID'],
            'inventory' => ['inventory', 'iID'],
            'groupassociation' => ['groupMembers', 'gmID'],
        ][$type];
        return $binding && self::query("SELECT 1 FROM `$table` WHERE `$key` = ? FOR UPDATE", [$binding['raoLocalID']])->fetchColumn()
            ? $binding : [];
    }

    /**
     * The local host of this source host was deleted, and its rows went with
     * it. Drop their bindings, so that the next Apply adds them to the host
     * that replaces it. On a host that still exists, such a binding records
     * that an admin removed the row here, and Apply must keep it.
     */
    private static function forgetDeleted(string $server, int $source, array $data): void
    {
        foreach (['macaddressassociation', 'inventory', 'groupassociation'] as $type) {
            foreach ($data[$type] ?? [] as $id => $row) {
                if (self::ofHost($row, $server, $source) && !self::liveBinding($server, $type, $id)) {
                    self::query(
                        'DELETE FROM remoteApplyObjects WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?',
                        [$server, $type, $id]
                    );
                }
            }
        }
    }

    /**
     * A source gives an object that was deleted and added again a new ID. When
     * the local row is bound to an old ID that this complete export no longer
     * has, the binding moves to the new ID.
     *
     * @return bool False when the old ID is still in the export, or the row is bound to another server.
     */
    private static function rebind(string $server, string $type, int $id, int $local, array $export): bool
    {
        $old = self::query(
            'SELECT raoServerID, raoSourceID FROM remoteApplyObjects WHERE raoType = ? AND raoLocalID = ? FOR UPDATE',
            [$type, $local]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$old || ($server === $old['raoServerID'] && $id === (int)$old['raoSourceID'])) {
            return true;
        }
        if ($server !== $old['raoServerID'] || isset($export[$type][(int)$old['raoSourceID']])) {
            return false;
        }
        self::query('DELETE FROM remoteApplyObjects WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?', [$server, $type, $id]);
        self::query(
            'UPDATE remoteApplyObjects SET raoSourceID = ? WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?',
            [$id, $server, $type, (int)$old['raoSourceID']]
        );
        return true;
    }

    /** @return bool Whether the caller may know of this local object. */
    private static function visible(string $type, int $local): bool
    {
        if (in_array($type, ['group', 'host'], true)) {
            return self::allows($type, 'edit', $local);
        }
        if ('groupassociation' === $type) {
            $edge = self::query('SELECT gmGroupID,gmHostID FROM groupMembers WHERE gmID = ?', [$local])
                ->fetch(\PDO::FETCH_ASSOC);
            return !$edge || (self::allows('group', 'edit', (int)$edge['gmGroupID'])
                && self::allows('host', 'view', (int)$edge['gmHostID']));
        }
        $host = (int)self::query('inventory' === $type
            ? 'SELECT iHostID FROM inventory WHERE iID = ?'
            : 'SELECT hmHostID FROM hostMAC WHERE hmID = ?', [$local])->fetchColumn();
        return !$host || self::allows('host', 'edit', $host);
    }

    /**
     * Every line of the report passes here. A record is hidden when it, its
     * host, or an end of its membership is bound to an object that the caller
     * may not know of.
     */
    private static function hidden(string $server, string $type, int $id, array $row): bool
    {
        $refs = [[$server, $type, $id]];
        if (isset($row['hostId'])) {
            $refs[] = [$server, 'host', $row['hostId']];
        }
        foreach (['group', 'host'] as $end) {
            if (isset($row[$end])) {
                $refs[] = [$row[$end]['serverId'], $end, $row[$end]['id']];
            }
        }
        foreach ($refs as [$owner, $kind, $source]) {
            $local = (int)(self::binding($owner, $kind, $source)['raoLocalID'] ?? 0);
            if ($local && !self::visible($kind, $local)) {
                return true;
            }
        }
        return false;
    }

    private static function record(string $server, string $type, int $id, ?int $local, array $seen, array $applied): void
    {
        $key = [$server, $type, $id];
        $values = [$local, json_encode($seen, JSON_THROW_ON_ERROR), json_encode($applied, JSON_THROW_ON_ERROR)];
        if (self::binding($server, $type, $id)) {
            self::query(
                'UPDATE remoteApplyObjects SET raoLocalID = ?, raoSeen = ?, raoApplied = ?, raoMissing = 0'
                . ' WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?',
                array_merge($values, $key)
            );
            return;
        }
        self::query(
            'INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            array_merge($key, $values)
        );
    }

    /** @return array The values with no conflicting local edit, plus conflicts. */
    private static function values(array $remote, array $local, array $old): array
    {
        $seen = (array)json_decode($old['raoSeen'] ?? '[]', true);
        $applied = (array)json_decode($old['raoApplied'] ?? '[]', true);
        $next = $local;
        $conflicts = [];
        foreach ($remote as $key => $value) {
            if ($value === $local[$key]) {
                $applied[$key] = $value;
            } elseif (array_key_exists($key, $applied) && $applied[$key] === $local[$key]) {
                $next[$key] = $applied[$key] = $value;
            } elseif (!array_key_exists($key, $seen) || $seen[$key] !== $value || ($applied[$key] ?? null) !== $value) {
                $conflicts[] = $key;
            }
        }
        return [$next, $applied, $conflicts];
    }

    /** @param array $local The local host to name in the report, or nothing. */
    private static function conflict(
        array &$summary,
        string $server,
        string $type,
        int $id,
        array $row,
        array $fields,
        array $local = [],
        string $reason = ''
    ): void {
        if ($fields && !self::hidden($server, $type, $id, $row)) {
            $summary['conflicts'][] = ['type' => $type, 'id' => $id, 'fields' => $fields]
                + ($local ? ['local' => $local] : [])
                + ('' === $reason ? [] : ['reason' => $reason]);
        }
    }

    /**
     * The local host that has a MAC of this source host. The primary MAC is
     * tried first. A host that the caller may not see is never named, and a
     * temporary firmware host is never named to anyone.
     *
     * @param int $except The local host that is bound already, or 0.
     *
     * @return array Its `id` and `name`, or nothing.
     */
    private static function macOwner(array $macs, int $except = 0): array
    {
        usort($macs, static fn (array $a, array $b): int => $b['primary'] <=> $a['primary']);
        $regular = Host::regularHostWhere('hmHostID') ?? '1';
        foreach ($macs as $mac) {
            foreach (self::query("SELECT hostID, hostName FROM hostMAC JOIN hosts ON hostID = hmHostID
                WHERE hmMAC = ? AND hmHostID <> ? AND $regular ORDER BY hostID", [$mac['mac'], $except])->fetchAll(\PDO::FETCH_ASSOC) as $host) {
                if (self::allows('host', 'view', (int)$host['hostID'])) {
                    return ['id' => (int)$host['hostID'], 'name' => $host['hostName']];
                }
            }
        }
        return [];
    }

    private static function object(
        string $server,
        string $type,
        int $id,
        array $row,
        array $macs,
        int $site,
        array $export,
        array &$summary,
        int $imagePeer,
        array &$bootFiles
    ): void {
        $host = 'host' === $type;
        $hasImage = $host && $imagePeer > 0 && array_key_exists('imageAssignment', $row);
        // The source has the capability and left this host out. A null is a
        // cleared assignment, so only a missing key counts.
        $unshared = $host && $imagePeer > 0 && !array_key_exists('imageAssignment', $row);
        $image = $row['imageAssignment'] ?? null;
        // Present on every host of a run that takes deployment settings.
        $settings = $host ? $row['settings'] ?? null : null;
        unset($row['imageAssignment'], $row['settings']);
        $table = $host ? 'hosts' : 'groups';
        $primary = array_filter($macs, static fn (array $mac): bool => $mac['primary']);
        $old = self::binding($server, $type, $id);
        if (!$old) {
            // Added again at the source: a host is known by its primary MAC, a group by its name.
            $known = (int)($host
                ? self::query('SELECT hmHostID FROM hostMAC WHERE hmMAC = ? AND hmPrimary = 1', [reset($primary)['mac'] ?? ''])
                : self::query('SELECT groupID FROM `groups` WHERE groupName = ?', [$row['name']]))->fetchColumn();
            if ($known && self::allows($type, 'edit', $known) && self::rebind($server, $type, $id, $known, $export)) {
                $old = self::binding($server, $type, $id);
            }
        }
        $local = (int)($old['raoLocalID'] ?? 0);
        $current = $local ? self::query(
            "SELECT `{$type}Name` AS name, `{$type}ExportOrigin` AS origin FROM `$table` WHERE `{$type}ID` = ? FOR UPDATE",
            [$local]
        )->fetch(\PDO::FETCH_ASSOC) : null;
        if ($local && (!$current || 'imported' !== $current['origin'])) {
            // The bound host was deleted or is this server's own again: name the host that has the MAC now.
            self::conflict($summary, $server, $type, $id, $row, ['binding'], self::macOwner($macs));
            return;
        }
        self::authorize($type, $local ? 'edit' : 'create', $local);
        $duplicate = self::query(
            "SELECT `{$type}ID` FROM `$table` WHERE `{$type}Name` = ? AND `{$type}ID` <> ? FOR UPDATE",
            [$row['name'], $local]
        )->fetchColumn();
        if ($duplicate !== false || ($host && count($primary) > 1)
            || (!$local && $host && (count($primary) !== 1 || reset($primary)['pending']))
        ) {
            // A host with the same name often has the same MAC too.
            self::conflict(
                $summary,
                $server,
                $type,
                $id,
                $row,
                [$duplicate !== false ? 'name' : 'primary'],
                self::macOwner($macs, $local)
            );
            return;
        }
        if ($host) {
            foreach ($macs as $mac) {
                if (false !== self::query('SELECT hmID FROM hostMAC WHERE hmMAC = ? AND hmHostID <> ? FOR UPDATE', [
                    $mac['mac'], $local,
                ])->fetchColumn()) {
                    self::conflict($summary, $server, $type, $id, $row, ['mac'], self::macOwner($macs, $local));
                    return;
                }
            }
        }
        if (!$local) {
            // This server's MAC filter can refuse the address. addPriMAC() would then stop the apply.
            if ($host && !self::parseMacList(reset($primary)['mac'])) {
                self::conflict($summary, $server, $type, $id, $row, ['mac']);
                return;
            }
            $site = self::site($type, $site);
            $item = $host ? new Host() : new Group();
            $item->plainInsert()->set('name', $row['name'])->markImportedOrigin(true);
            if ($host) {
                $item->addPriMAC(reset($primary)['mac']);
            }
            if (!$item->save()) {
                throw new \RuntimeException(_('The imported record could not be saved.'));
            }
            $local = (int)$item->get('id');
            if ($site > 0) {
                Site::addNewMember($type, $local, $site);
            }
            ++$summary['created'];
            $applied = $row;
        } else {
            [$next, $applied, $conflicts] = self::values($row, ['name' => $current['name']], $old);
            self::conflict($summary, $server, $type, $id, $row, $conflicts);
            if ($next['name'] !== $current['name']) {
                $item = $host ? new Host($local) : new Group($local);
                if (!$item->set('name', $next['name'])->save()) {
                    throw new \RuntimeException(_('The imported record could not be saved.'));
                }
                ++$summary['updated'];
            }
        }
        if ($hasImage) {
            $reason = self::applyImage($imagePeer, $local, $image, $applied, $summary);
            if ('' !== $reason) {
                self::conflict($summary, $server, $type, $id, $row, ['imageAssignment'], [], $reason);
            }
        } elseif ($unshared && !self::hidden($server, $type, $id, $row)) {
            // A total only: a source can leave many hosts out on every run.
            ++$summary['unshared'];
        }
        if (null !== $settings) {
            self::applySettings($server, $id, $row, $local, $settings, $applied, $summary, $bootFiles);
        }
        self::record($server, $type, $id, $local, $row, $applied);
        if ($host && $macs) {
            self::macs($server, $id, $local, $macs, !$current, $export, $summary);
        }
    }

    /**
     * Resolve a reference through the native Pick of this pair. Only a
     * successful write establishes the local value managed by Apply.
     */
    private static function applyImage(int $peer, int $host, ?array $reference, array &$applied, array &$summary): string
    {
        $hostRow = self::lockedRegularHost($host, 'hostImage');
        if (!$hostRow) {
            return '';
        }
        self::authorize('host', 'edit', $host);
        self::authorize('image', 'view');
        $current = (int)$hostRow['hostImage'];
        if (null === $reference) {
            // Only an image that Apply set here follows the source.
            return $current && $current === (int)($applied['imageAssignment']['local'] ?? 0)
                ? _('The source cleared its image assignment. Review the local image.') : '';
        }
        $pick = self::query(
            'SELECT l.*, r.rsStorageGroupID FROM remoteImages l JOIN remoteServers r ON r.rsID=l.riRemoteServerID'
            . ' WHERE l.riRemoteServerID=? AND l.riRemoteImageID=? FOR UPDATE',
            [$peer, $reference['id']]
        )->fetch(\PDO::FETCH_ASSOC);
        $imageID = (int)($pick['riLocalImageID'] ?? 0);
        if (!$imageID || !self::allows('image', 'view', $imageID) || !WimEdition::mayGive($imageID)) {
            return _('No available mapped image. Review this assignment.');
        }
        if ($current === $imageID) {
            return '';
        }
        $previous = $applied['imageAssignment'] ?? [];
        if ($current !== (int)($previous['local'] ?? 0)) {
            return $current ? _('The host has a local image assignment. Review it before changing it.')
                : _('The image was removed from this host on this server. Apply leaves it empty.');
        }
        if (($previous['source'] ?? null) === $reference['id'] && ($previous['link'] ?? null) !== (int)$pick['riID']) {
            return _('The source image link changed. Review this assignment.');
        }
        if (RemoteImage::STATE_IDLE !== $pick['riState'] || null === $pick['riLastSuccess']
            || '' === $pick['riManifestSha256']
            || $reference['generation'] !== (int)$pick['riRemoteGeneration'] || null === $pick['riRemoteGeneration']
            || null === $pick['riLocalGeneration']
        ) {
            return _('The mapped image is waiting for a verified current copy.');
        }
        // Apply only reads the image, node and verification rows, so shared locks do not stall their other readers.
        $image = self::query('SELECT imageEnabled, imageGeneration FROM images WHERE imageID=? LOCK IN SHARE MODE', [$imageID])
            ->fetch(\PDO::FETCH_ASSOC);
        if (!$image || 1 !== (int)$image['imageEnabled']
            || (int)$pick['riLocalGeneration'] !== (int)$image['imageGeneration']
            || !self::verifiedPick($imageID, (int)$image['imageGeneration'], (int)$pick['rsStorageGroupID'])
        ) {
            return _('The mapped image is waiting for a verified current copy.');
        }
        if (self::hasActiveTask($host)) {
            return _('The host has an active task. Review the image assignment after it finishes.');
        }
        if (!(new Host($host))->set('imageID', $imageID)->save()) {
            throw new \RuntimeException(_('The image assignment could not be saved.'));
        }
        $applied['imageAssignment'] = ['local' => $imageID, 'source' => $reference['id'], 'link' => (int)$pick['riID']];
        ++$summary['updated'];
        return '';
    }

    /**
     * Lock and read a host that Apply may give values to. A pending host and a
     * firmware maintenance host get none.
     *
     * @return array|false
     */
    private static function lockedRegularHost(int $host, string $columns)
    {
        $regular = Host::regularHostWhere('hostID') ?? '1=1';
        return self::query("SELECT $columns FROM hosts WHERE hostID=? AND hostPending=0 AND ($regular) FOR UPDATE", [$host])
            ->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return bool Whether the host has a task in the queue or in progress. */
    private static function hasActiveTask(int $host): bool
    {
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        $marks = implode(',', array_fill(0, count($states), '?'));
        return false !== self::query(
            "SELECT taskID FROM tasks WHERE taskHostID=? AND taskStateID IN ($marks) LIMIT 1 FOR UPDATE",
            array_merge([$host], $states)
        )->fetchColumn();
    }

    /**
     * The names that the host page gives these settings, for a report line.
     *
     * @param string[] $fields The export fields.
     */
    private static function settingNames(array $fields): string
    {
        $names = [
            'kernel' => _('Host Kernel'),
            'kernelArgs' => _('Host Kernel Arguments'),
            'kernelDevice' => _('Host Primary Disk'),
            'init' => _('Host Init'),
            'biosExit' => _('Host BIOS Exit Type'),
            'efiExit' => _('Host EFI Exit Type'),
            'adDomain' => _('Active Directory Domain Name'),
            'adOu' => _('Active Directory Organizational Unit'),
        ];
        return implode(', ', array_map(static fn (string $field): string => $names[$field] ?? $field, $fields));
    }

    /**
     * Give a host the deployment settings of its source, field by field. A
     * local edit stays and is a conflict. The last applied values are kept
     * under `settings`, so a run with the option off does not lose them.
     *
     * @param array $offer     The `values` and `bad` fields of validateSettings().
     * @param array $bootFiles The boot file lists that this run has read.
     */
    private static function applySettings(
        string $server,
        int $id,
        array $row,
        int $host,
        array $offer,
        array &$applied,
        array &$summary,
        array &$bootFiles
    ): void {
        $fields = V2PeerExport::hostSettingsFields();
        $select = [];
        foreach (V2PeerExport::hostSettingsColumns() as $field => $column) {
            $select[] = "`$column` AS `$field`";
        }
        // Read for the domain rule below. It is no synced field, and is never written.
        $select[] = '`hostUseAD` AS `useAD`';
        $current = self::lockedRegularHost($host, implode(',', $select));
        if (!$current) {
            return;
        }
        self::authorize('host', 'edit', $host);
        $current = array_map('strval', $current);
        $joins = !in_array($current['useAD'], ['', '0'], true);
        unset($current['useAD']);
        $named = static function (array $names): array {
            return array_map(static function (string $name): string {
                return 'settings.' . $name;
            }, $names);
        };
        $remote = $offer['values'];
        // A domain has no letter case, so another spelling is no change.
        if (isset($remote['adDomain']) && 0 === strcasecmp($remote['adDomain'], $current['adDomain'])) {
            $remote['adDomain'] = $current['adDomain'];
        }
        self::conflict($summary, $server, 'host', $id, $row, $named($offer['bad']), [], sprintf(
            _('The source sent no value that this server can use for: %s. The local value stays.'),
            self::settingNames($offer['bad'])
        ));
        // A boot file must exist here. A folder that cannot be read lists nothing, so it refuses too.
        foreach (['kernel', 'init'] as $field) {
            if (!isset($remote[$field]) || '' === $remote[$field] || $remote[$field] === $current[$field]) {
                continue;
            }
            if (!isset($bootFiles[$field])) {
                $bootFiles[$field] = FOGPage::kernelFileList($field);
            }
            if (!in_array($remote[$field], $bootFiles[$field], true)) {
                self::conflict($summary, $server, 'host', $id, $row, $named([$field]), [], sprintf(
                    _('%1$s: this server has no boot file "%2$s". The local value stays.'),
                    self::settingNames([$field]),
                    $remote[$field]
                ));
                unset($remote[$field]);
            }
        }
        $baseline = $applied['settings'] ?? [];
        $old = $baseline;
        foreach (array_keys($remote) as $field) {
            // With no baseline, an empty local value is not a local choice.
            if (!isset($old[$field]) && '' === $current[$field]) {
                $old[$field] = '';
            }
        }
        [$next, $tracked, $conflicts] = self::values(
            $remote,
            $current,
            ['raoApplied' => json_encode($old, JSON_THROW_ON_ERROR)]
        );
        self::conflict($summary, $server, 'host', $id, $row, $named($conflicts), [], sprintf(
            _('This server has another value for: %s. The local value stays.'),
            self::settingNames($conflicts)
        ));
        $changes = array_diff_assoc($next, $current);
        // The join account of this server is used against the domain, so a
        // source cannot move a joining host to another domain.
        if ($joins && isset($changes['adDomain'])) {
            unset($changes['adDomain'], $tracked['adDomain']);
            $tracked += array_intersect_key($baseline, ['adDomain' => true]);
            self::conflict($summary, $server, 'host', $id, $row, $named(['adDomain']), [], sprintf(
                _('This host joins the domain with an account of this server, so its domain stays. To change it, set it by hand. The source has "%s".'),
                $remote['adDomain']
            ));
        }
        if ($changes && self::hasActiveTask($host)) {
            foreach (array_keys($changes) as $field) {
                unset($tracked[$field]);
            }
            $tracked += $baseline;
            $waiting = array_keys($changes);
            self::conflict($summary, $server, 'host', $id, $row, $named($waiting), [], sprintf(
                _('The host has an active task. Review these settings after it finishes: %s'),
                self::settingNames($waiting)
            ));
            $changes = [];
        }
        if ($changes) {
            $item = new Host($host);
            foreach ($changes as $field => $value) {
                $item->set($fields[$field], $value);
            }
            if (!$item->save()) {
                throw new \RuntimeException(_('The host settings could not be saved.'));
            }
            ++$summary['updated'];
        }
        $applied['settings'] = $tracked;
    }

    private static function verifiedPick(int $image, int $generation, int $group): bool
    {
        $node = (int)self::query(
            'SELECT ngmID FROM nfsGroupMembers JOIN imageVerifications ON ivNodeID=ngmID'
            . ' WHERE ngmGroupID=? AND ngmIsMasterNode=1 AND ngmIsEnabled=1'
            . ' AND ivImageID=? AND ivGeneration=? AND ivState=? LOCK IN SHARE MODE',
            [$group, $image, $generation, ImageIntegrity::VERIFIED]
        )->fetchColumn();
        if (!$node) {
            return false;
        }
        try {
            StoragePaths::resolve(new Image($image), new StorageNode($node));
        } catch (\PDOException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            // The storage pool cannot be used now. The caller assigns nothing
            // and reports the image as waiting; the next apply asks again.
            return false;
        }
        return true;
    }

    private static function macs(string $server, int $source, int $host, array $rows, bool $new, array $export, array &$summary): void
    {
        $changes = [];
        $current = self::query(
            'SELECT hmID, hmMAC, hmPrimary, hmPending FROM hostMAC WHERE hmHostID = ? FOR UPDATE',
            [$host]
        )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        $primary = array_map(static fn (array $row): bool => (bool)$row['hmPrimary'], $current);
        foreach ($rows as $id => $full) {
            $row = array_diff_key($full, ['hostId' => 0]);
            $match = array_search($row['mac'], array_map(static fn (array $item): string => strtolower($item['hmMAC']), $current), true);
            $old = self::binding($server, 'macaddressassociation', $id);
            if (!$old && false !== $match && self::rebind($server, 'macaddressassociation', $id, (int)$match, $export)) {
                $old = self::binding($server, 'macaddressassociation', $id);
            }
            $local = (int)($old['raoLocalID'] ?? 0);
            if (($local && (!isset($current[$local]) || (false !== $match && (int)$match !== $local)))
                || (!$local && false !== $match && !$new)
            ) {
                self::conflict($summary, $server, 'macaddressassociation', $id, $full, ['mac']);
                continue;
            }
            $local = $local ?: (int)$match;
            $before = $local ? [
                'mac' => strtolower($current[$local]['hmMAC']),
                'primary' => (bool)$current[$local]['hmPrimary'],
                'pending' => (bool)$current[$local]['hmPending'],
            ] : [];
            [$next, $applied, $conflicts] = $local && !$new
                ? self::values($row, $before, $old) : [$row, $row, []];
            // The MAC filter of this server, as Pull group and the primary MAC of a new host have it.
            if ($next['mac'] !== ($before['mac'] ?? '') && !self::parseMacList($next['mac'])) {
                self::conflict($summary, $server, 'macaddressassociation', $id, $full, ['mac']);
                continue;
            }
            self::conflict($summary, $server, 'macaddressassociation', $id, $full, $conflicts);
            $primary[$local ?: -$id] = $next['primary'];
            $changes[$id] = [$local, $row, $before, $next, $applied];
        }
        if (count(array_filter($primary)) !== 1) {
            self::conflict($summary, $server, 'host', $source, [], ['primary']);
            return;
        }
        foreach ($changes as $id => [$local, $row, $before, $next, $applied]) {
            if ($before !== $next) {
                $item = $local ? new MACAddressAssociation($local)
                    : (new MACAddressAssociation())->plainInsert()->set('hostID', $host);
                $item->set('mac', $next['mac'])->set('primary', (int)$next['primary'])->set('pending', (int)$next['pending']);
                if (!$item->save()) {
                    throw new \RuntimeException(_('The imported record could not be saved.'));
                }
                ++$summary[$local ? 'updated' : 'created'];
                $local = (int)$item->get('id');
            }
            self::record($server, 'macaddressassociation', $id, $local, $row, $applied);
        }
    }

    private static function inventory(string $server, int $id, array $row, array $export, array &$summary, string $localServer): void
    {
        $reference = $row['host'] ?? null;
        if (null === $reference) {
            $host = self::endpoint($server, 'host', $row['hostId']);
        } elseif ($reference['serverId'] === $localServer) {
            // A temporary firmware host never leaves this server, so no row can name it.
            $regular = Host::regularHostWhere('hostID') ?? '1';
            $host = (int)self::query(
                "SELECT hostID FROM hosts WHERE hostID=? AND hostExportOrigin='local' AND hostPending=0 AND $regular FOR UPDATE",
                [$reference['id']]
            )->fetchColumn();
        } else {
            $host = self::endpoint($reference['serverId'], 'host', $reference['id']);
            if ($host) {
                $host = (int)self::query('SELECT hostID FROM hosts WHERE hostID=? AND hostPending=0 FOR UPDATE', [$host])->fetchColumn();
            }
        }
        if (!$host || null === $row[V2PeerExport::COLLECTED]) {
            return;
        }
        if (null === $reference) {
            self::authorize('host', 'edit', $host);
        } elseif (!self::allows('host', 'edit', $host)) {
            // Any server can observe any host. One that this user may not edit
            // is skipped like an unknown one, so it does not stop the others.
            return;
        }
        $time = (int)strtotime($row[V2PeerExport::COLLECTED]);
        if ($time > time() + self::INVENTORY_CLOCK_SKEW) {
            self::conflict(
                $summary,
                $server,
                'inventory',
                $id,
                $row,
                [V2PeerExport::COLLECTED],
                [],
                _('The collection time is more than five minutes ahead of this server.')
            );
            return;
        }
        $stamp = gmdate('Y-m-d H:i:s', $time);
        $current = self::query('SELECT * FROM inventory WHERE iHostID = ? FOR UPDATE', [$host])
            ->fetch(\PDO::FETCH_ASSOC) ?: [];
        $local = (int)($current['iID'] ?? 0);
        if (null === $reference && $local && !self::rebind($server, 'inventory', $id, $local, $export)) {
            self::conflict($summary, $server, 'inventory', $id, $row, ['binding']);
            return;
        }
        if ($current && null !== $current['iObservedAt'] && $stamp <= $current['iObservedAt']) {
            // Seeing an older or equal observation still clears a previous visibility mark.
            if (null === $reference && self::binding($server, 'inventory', $id)) {
                self::query("UPDATE remoteApplyObjects SET raoMissing = 0 WHERE raoServerID = ? AND raoType = 'inventory' AND raoSourceID = ?", [$server, $id]);
            }
            return;
        }
        $columns = V2PeerExport::hardwareFields();
        $incoming = array_intersect_key($row, $columns);
        $baseline = self::inventoryBaseline($local, $current);
        $known = array_intersect_key($incoming, $baseline);
        $applied = $incoming + $baseline;
        if ($known) {
            $localValues = [];
            foreach ($known as $field => $value) {
                $localValues[$field] = (string)$current[$columns[$field]];
            }
            $previous = json_encode($baseline, JSON_THROW_ON_ERROR);
            [$next, $tracked, $conflicts] = self::values($known, $localValues, ['raoSeen' => $previous, 'raoApplied' => $previous]);
            self::conflict($summary, $server, 'inventory', $id, $row, $conflicts);
            if ($conflicts) {
                return;
            }
            $incoming = $next + $incoming;
            $applied = $tracked + $applied;
        }
        $sets = ['iObservedAt = ?'];
        $params = [$stamp];
        if (V2PeerExport::hasObservations()) {
            $sets[] = 'iObserverServerID = ?';
            $sets[] = 'iObservation = ?';
            $params[] = $server;
            $params[] = json_encode($applied + ['_collected' => $stamp], JSON_THROW_ON_ERROR);
        }
        foreach ($incoming as $field => $value) {
            $sets[] = '`' . $columns[$field] . '` = ?';
            $params[] = $value;
        }
        if ($local) {
            self::query('UPDATE inventory SET ' . implode(', ', $sets) . ' WHERE iID = ?', array_merge($params, [$local]));
            ++$summary['updated'];
        } else {
            self::query('INSERT INTO inventory SET ' . implode(', ', $sets) . ', iHostID = ?', array_merge($params, [$host]));
            $local = (int)self::$DB->link()->lastInsertId();
            ++$summary['created'];
        }
        if (null === $reference) {
            self::record($server, 'inventory', $id, $local, $row, $applied + [V2PeerExport::COLLECTED => $stamp]);
        }
    }

    /** The last trusted values, before any manual changes to the inventory row. */
    private static function inventoryBaseline(int $id, array $current): array
    {
        if (!$id) {
            return [];
        }
        if (isset($current['iObservation'])) {
            $snapshot = (array)json_decode($current['iObservation'], true);
            if (($snapshot['_collected'] ?? null) === $current['iObservedAt']) {
                return array_intersect_key($snapshot, V2PeerExport::hardwareFields());
            }
        }
        $legacy = (array)json_decode((string)self::query(
            "SELECT raoApplied FROM remoteApplyObjects WHERE raoType='inventory' AND raoLocalID=?",
            [$id]
        )->fetchColumn(), true);
        if ($legacy && ($legacy[V2PeerExport::COLLECTED] ?? null) === $current['iObservedAt']) {
            return array_intersect_key($legacy, V2PeerExport::hardwareFields());
        }
        return [];
    }

    private static function endpoint(string $server, string $type, int $id): int
    {
        $local = (int)(self::binding($server, $type, $id)['raoLocalID'] ?? 0);
        if (!$local) {
            return 0;
        }
        $table = 'host' === $type ? 'hosts' : 'groups';
        $origin = self::query("SELECT `{$type}ExportOrigin` FROM `$table` WHERE `{$type}ID` = ? FOR UPDATE", [$local])
            ->fetchColumn();
        return 'imported' === $origin ? $local : 0;
    }

    /** Only an edge between two objects of the source itself is applied. A source speaks for no other server. */
    private static function membership(string $server, int $id, array $row, array $export, array &$summary, array &$links): void
    {
        $own = $server === $row['group']['serverId'] && $server === $row['host']['serverId'];
        $group = $own ? self::endpoint($server, 'group', $row['group']['id']) : 0;
        $host = $own ? self::endpoint($server, 'host', $row['host']['id']) : 0;
        $old = self::binding($server, 'groupassociation', $id);
        if ($group) {
            self::authorize('group', 'edit', $group);
        }
        if ($host) {
            self::authorize('host', 'view', $host);
        }
        $local = (int)($old['raoLocalID'] ?? 0);
        if (!$group || !$host) {
            self::record($server, 'groupassociation', $id, $local ?: null, $row, []);
            if (!self::hidden($server, 'groupassociation', $id, $row)) {
                $summary['pending'][] = ['type' => 'groupassociation', 'id' => $id] + $row;
            }
            return;
        }
        $existing = (int)self::query(
            'SELECT gmID FROM groupMembers WHERE gmGroupID = ? AND gmHostID = ? FOR UPDATE',
            [$group, $host]
        )->fetchColumn();
        if (!$local && $existing && !self::rebind($server, 'groupassociation', $id, $existing, $export)) {
            self::conflict($summary, $server, 'groupassociation', $id, $row, ['binding']);
            return;
        }
        $local = $local ?: (int)(self::binding($server, 'groupassociation', $id)['raoLocalID'] ?? 0);
        if (($local && $existing !== $local) || isset($links[$group][$host])) {
            self::conflict($summary, $server, 'groupassociation', $id, $row, ['binding']);
            return;
        }
        if ($existing && !$local) {
            return; // A local link remains theirs.
        }
        if (!$local) {
            $links[$group][$host] = [$id, $row];
            return;
        }
        self::record($server, 'groupassociation', $id, $local, $row, $row);
    }

    /** Add the new members of each group in one save. */
    private static function link(string $server, array $links, array &$summary): void
    {
        foreach ($links as $group => $hosts) {
            if (!(new Group($group))->addHost(array_keys($hosts))->save()) {
                throw new \RuntimeException(_('The imported record could not be saved.'));
            }
            foreach ($hosts as $host => [$id, $row]) {
                $local = (int)self::query('SELECT gmID FROM groupMembers WHERE gmGroupID = ? AND gmHostID = ?', [$group, $host])
                    ->fetchColumn();
                if (!$local) {
                    throw new \RuntimeException(_('The imported record could not be saved.'));
                }
                ++$summary['created'];
                self::record($server, 'groupassociation', $id, $local, $row, $row);
            }
        }
    }

    /** An object outside the caller's sites is left as it is and is not in the report. */
    private static function markMissing(string $server, array $export, array &$summary, bool $observations = false): int
    {
        $bindings = self::query(
            'SELECT raoType,raoSourceID,raoLocalID,raoMissing FROM remoteApplyObjects WHERE raoServerID = ? AND raoType NOT IN (?, ?)',
            [$server, RemoteHostSnapinApply::MEMORY, RemoteHostPrinterApply::MEMORY]
        )->fetchAll(\PDO::FETCH_ASSOC);
        $changed = 0;
        foreach ($bindings as $old) {
            $type = $old['raoType'];
            if ($observations && 'inventory' === $type) {
                continue;
            }
            $id = (int)$old['raoSourceID'];
            $missing = !isset($export[$type][$id]);
            if ($missing) {
                $local = (int)$old['raoLocalID'];
                if ($local && !self::visible($type, $local)) {
                    continue;
                }
                $summary['missing'][] = ['type' => $type, 'id' => $id];
            }
            if ($missing !== (bool)$old['raoMissing']) {
                $changed += self::query(
                    'UPDATE remoteApplyObjects SET raoMissing = ? WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?',
                    [(int)$missing, $server, $type, $id]
                )->rowCount();
            }
        }
        return $changed;
    }
}
