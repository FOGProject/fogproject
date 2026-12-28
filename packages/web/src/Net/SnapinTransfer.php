<?php

namespace FOG\Net;

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\APIToken;
use FOG\Items\StorageNode;
use FOG\Router\HttpsOnly;
use FOG\Service\FOGService;

/** Short-lived, read-only grants for an independent server's snapin pull. */
final class SnapinTransfer extends FOGBase
{
    const PERMISSION = 'snapintransfer.pull';
    const PREFIX = 'fogsnapin_';
    const TTL = 300;
    /** Downloads that one API token may run at the same time. */
    const MAX_PER_TOKEN = 2;
    /** Seconds in the Retry-After of a 429. */
    const RETRY_AFTER = 30;

    public static function isToken(string $token): bool
    {
        return 1 === preg_match('/\Afogsnapin_[a-f0-9]{64}\z/', $token);
    }

    /**
     * Whether the content request arrived over TLS on this machine. The grant
     * names the node's own HTTPS address, so no proxy setting is read: a
     * storage node does not have it.
     */
    public static function isHttps(): bool
    {
        return HttpsOnly::requestIsHttps($_SERVER, '');
    }

    /** Wildcard and legacy unscoped tokens do not opt a pairing into this grant. */
    public static function explicitScope(APIToken $token): bool
    {
        return in_array(self::PERMISSION, $token->scopes() ?? [], true);
    }

    public static function current(int $id): ?array
    {
        return ContentToken::rows(
            'SELECT sID, sName, sFilePath, sHash, sSize, (sArgs <> \'\' OR sRunWithArgs <> \'\') AS hasArguments'
            . ' FROM snapins WHERE sID=:id AND sAllowRemotePull=1 AND sHash REGEXP :sha AND sSize >= 0',
            [':id' => $id, ':sha' => '^[0-9a-fA-F]{128}$']
        )[0] ?? null;
    }

    public static function summary(array $row): array
    {
        return [
            'id' => (int)$row['sID'],
            'name' => (string)$row['sName'],
            'size' => (int)$row['sSize'],
            'sha512' => strtolower((string)$row['sHash']),
            'hasArguments' => (bool)$row['hasArguments'],
        ];
    }

    /**
     * The serving nodes of each snapin, in one query. Reuse the primary
     * storage group used by the snapin hash scanner.
     *
     * @param int[] $ids The snapins.
     *
     * @return array snapin ID => node rows
     */
    private static function nodes(array $ids): array
    {
        $marks = [];
        $binds = [];
        foreach (array_values($ids) as $i => $id) {
            $marks[] = ':s' . $i;
            $binds[':s' . $i] = (int)$id;
        }
        $out = [];
        if ([] === $marks) {
            return $out;
        }
        foreach (ContentToken::rows(
            'SELECT sID, ngmID, ngmGroupID, ngmHostname FROM snapins JOIN nfsGroupMembers'
            . ' ON ngmGroupID=(SELECT sgaStorageGroupID FROM snapinGroupAssoc WHERE sgaSnapinID=sID'
            . ' ORDER BY (sgaPrimary=1) DESC, sgaStorageGroupID LIMIT 1)'
            . ' WHERE sID IN (' . implode(',', $marks) . ')'
            . ' AND ngmIsMasterNode=1 AND ngmIsEnabled=1 AND ngmServeHttps=1 ORDER BY ngmID',
            $binds
        ) as $row) {
            $out[(int)$row['sID']][] = $row;
        }
        return $out;
    }

    /**
     * The node that serves each snapin. The catalog and the grant both use it.
     *
     * @param int[] $ids The snapins.
     *
     * @return array snapin ID => nodeID, url and pin; no entry without a node
     */
    public static function offers(array $ids): array
    {
        $io = ContentToken::defaultIo();
        $checked = [];
        $out = [];
        foreach (self::nodes($ids) as $id => $nodes) {
            foreach ($nodes as $node) {
                $nodeID = (int)$node['ngmID'];
                // A node is loaded, and its TLS key read, once.
                if (!array_key_exists($nodeID, $checked)) {
                    $address = trim((string)$node['ngmHostname']);
                    $checked[$nodeID] = '' === $address
                        || !Authorization::objectInScope('storagegroup', (int)$node['ngmGroupID'])
                        || !Authorization::objectInScope('storagenode', $nodeID)
                        ? null
                        : ContentToken::nodeConnection(new StorageNode($nodeID), $address, $io);
                }
                if (null !== $checked[$nodeID]) {
                    $out[$id] = ['nodeID' => $nodeID] + $checked[$nodeID];
                    break;
                }
            }
        }
        return $out;
    }

    public static function mint(array $row, array $offer, int $apiTokenID): ?array
    {
        $token = self::PREFIX . bin2hex(random_bytes(32));
        $expires = self::niceDate('now')->modify('+' . self::TTL . ' seconds');
        $item = self::summary($row);
        $saved = self::$DB->query(
            'INSERT INTO snapinTransfers (sptTokenHash,sptSnapinID,sptNodeID,sptAPITokenID,sptHash,sptSize,sptExpires)'
            . ' VALUES (:token,:snapin,:node,:api,:hash,:size,:expires)',
            [],
            [
                ':token' => hash('sha256', $token),
                ':snapin' => $item['id'],
                ':node' => $offer['nodeID'],
                ':api' => $apiTokenID,
                ':hash' => $item['sha512'],
                ':size' => $item['size'],
                ':expires' => $expires->format('Y-m-d H:i:s'),
            ]
        );
        if (false === $saved || false !== $saved->error) {
            return null;
        }
        return [
            'snapin' => $item,
            'url' => $offer['url'] . '?kind=peer-snapin',
            'pin' => $offer['pin'],
            'token' => $token,
            'expires' => gmdate('Y-m-d\TH:i:s\Z', $expires->getTimestamp()),
        ];
    }

    /** Recheck a grant on the main server, also for the signed node operation. */
    public static function check(string $token, ?array $servingNodes = null): ?array
    {
        if (!self::isToken($token)) {
            return null;
        }
        $grant = ContentToken::rows(
            'SELECT sptSnapinID,sptNodeID,sptAPITokenID,sptHash,sptSize FROM snapinTransfers'
            . ' WHERE sptTokenHash=:token AND sptExpires>:now',
            [':token' => hash('sha256', $token), ':now' => self::storageNow()]
        )[0] ?? null;
        if (null === $grant) {
            return null;
        }
        $nodeID = (int)$grant['sptNodeID'];
        if (null !== $servingNodes && !in_array($nodeID, $servingNodes, true)) {
            return null;
        }
        $api = new APIToken((int)$grant['sptAPITokenID']);
        if (null !== $api->refusal() || !self::explicitScope($api)) {
            return null;
        }
        $owner = (int)$api->get('userID');
        $scopes = $api->scopes();
        if (!Authorization::covers(Authorization::narrow(Authorization::ownerPermissions($owner), $scopes ?? []), self::PERMISSION)) {
            return null;
        }
        $id = (int)$grant['sptSnapinID'];
        TokenScope::bind($owner, $scopes);
        try {
            if (!Authorization::objectInScope('snapin', $id, $owner)
                || !Authorization::objectInScope('storagenode', $nodeID, $owner)
            ) {
                return null;
            }
            $current = self::current($id);
            if (null === $current || !hash_equals((string)$grant['sptHash'], strtolower((string)$current['sHash']))
                || (int)$grant['sptSize'] !== (int)$current['sSize']
            ) {
                return null;
            }
            foreach (self::nodes([$id])[$id] ?? [] as $node) {
                if ((int)$node['ngmID'] === $nodeID
                    && (null !== $servingNodes || FosTlsPin::isLocalHost(trim((string)$node['ngmHostname'])))
                ) {
                    return [
                        'node' => $nodeID,
                        'file' => basename((string)$current['sFilePath']),
                        'sha512' => (string)$grant['sptHash'],
                        'size' => (int)$grant['sptSize'],
                        'slot' => self::slotKey((int)$grant['sptAPITokenID']),
                    ];
                }
            }
        } finally {
            TokenScope::clear();
        }
        return null;
    }

    /** A storage node asks the main server on the existing authenticated channel. */
    public static function downloadGrant(string $token): ?array
    {
        if (!FOGService::onStorageNodeInstall()) {
            return self::check($token);
        }
        $answer = ContentEndpoint::mainClient()->send([['op' => 'snapinTransferCheck', 'token' => $token]]);
        $result = $answer[0] ?? [];
        return true === ($result['ok'] ?? false) && is_array($result['grant'] ?? null) ? $result['grant'] : null;
    }

    /**
     * The name of an API token in the download locks. Lock names are shared
     * by every database of a server, so the name holds the database too.
     */
    private static function slotKey(int $apiTokenID): string
    {
        return md5(self::$DB->link()->query('SELECT DATABASE()')->fetchColumn() . '|snapinTransfers|' . $apiTokenID);
    }

    /**
     * Takes the locks of one download, without a wait: one for the grant, and
     * one of the MAX_PER_TOKEN of its API token. Every node shares the
     * database, so the limits hold across nodes. The locks also end with the
     * database connection of the request.
     *
     * @param string $token The peer grant.
     * @param array  $grant What check() answered.
     *
     * @return callable|null releases the locks; null when the download must wait
     */
    public static function slot(string $token, array $grant): ?callable
    {
        $link = self::$DB->link();
        $held = [];
        $take = static function (string $name) use ($link, &$held): bool {
            $lock = $link->prepare('SELECT GET_LOCK(:name, 0)');
            $lock->execute([':name' => $name]);
            $got = '1' === (string)$lock->fetchColumn();
            $lock->closeCursor();
            if ($got) {
                $held[] = $name;
            }
            return $got;
        };
        $free = static function () use ($link, &$held): void {
            try {
                foreach ($held as $name) {
                    $lock = $link->prepare('SELECT RELEASE_LOCK(:name)');
                    $lock->execute([':name' => $name]);
                    $lock->closeCursor();
                }
            } catch (\Throwable $e) {
                // The locks go with the connection.
                unset($e);
            }
            $held = [];
        };
        $key = (string)($grant['slot'] ?? '');
        if ('' === $key) {
            return null;
        }
        try {
            if ($take('fog_snapin_pull_' . md5($token))) {
                for ($i = 1; $i <= self::MAX_PER_TOKEN; $i++) {
                    if ($take('fog_snapin_pull_' . $key . '_' . $i)) {
                        return $free;
                    }
                }
            }
            $free();
        } catch (\Throwable $e) {
            // No lock, no download.
            self::logFault('Snapin transfer lock: ' . $e->getMessage());
            $free();
        }
        return null;
    }

    /**
     * Open the file once and hash that handle. The caller sends the same
     * handle, so a file put at the path later is never sent.
     *
     * @return resource|false the handle at its start, or false
     */
    public static function verifiedFile(string $directory, array $grant)
    {
        $name = $grant['file'] ?? '';
        $size = $grant['size'] ?? null;
        $hash = $grant['sha512'] ?? '';
        $directory = trim($directory);
        if (!is_string($name) || basename($name) !== $name
            || in_array($name, ['', '.', '..', \FOG\Util\SyncPathRules::SNAPIN_PICK_STAGE], true)
            || !is_int($size) || $size < 0 || PHP_INT_MAX === $size
            || !is_string($hash) || 1 !== preg_match('/\A[0-9a-f]{128}\z/', $hash)
        ) {
            return false;
        }
        $root = '' === $directory ? false : realpath($directory);
        if (false === $root) {
            return false;
        }
        $prefix = rtrim($root, '/') . '/';
        $path = $prefix . $name;
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $source = @fopen($path, 'rb');
        if (false === $source) {
            return false;
        }
        $good = false;
        try {
            $before = fstat($source);
            if (false === $before || $size !== $before['size']
                || !ContentEndpoint::confined($source, $prefix, $path)
            ) {
                return false;
            }
            // A large file takes longer to hash than max_execution_time.
            set_time_limit(0);
            $digest = hash_init('sha512');
            if ($size !== hash_update_stream($digest, $source, $size + 1)
                || !hash_equals($hash, hash_final($digest))
            ) {
                return false;
            }
            // A write during the hash can change bytes that were read already.
            $after = fstat($source);
            foreach (['ino', 'size', 'mtime', 'ctime'] as $field) {
                if (false === $after || $before[$field] !== $after[$field]) {
                    return false;
                }
            }
            $good = rewind($source);
            return $good ? $source : false;
        } finally {
            if (!$good) {
                fclose($source);
            }
        }
    }
}
