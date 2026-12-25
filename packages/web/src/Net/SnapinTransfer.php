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
use FOG\Service\NodeReportClient;

/** Short-lived, read-only grants for an independent server's snapin pull. */
final class SnapinTransfer extends FOGBase
{
    const PERMISSION = 'snapintransfer.pull';
    const PREFIX = 'fogsnapin_';
    const TTL = 300;

    public static function isToken(string $token): bool
    {
        return 1 === preg_match('/\Afogsnapin_[a-f0-9]{64}\z/', $token);
    }

    public static function isHttps(): bool
    {
        return HttpsOnly::requestIsHttps($_SERVER, (string)self::getSetting('FOG_API_TRUSTED_PROXIES'));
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

    /** Reuse the primary storage group used by the snapin hash scanner. */
    private static function nodes(int $id): array
    {
        return ContentToken::rows(
            'SELECT ngmID, ngmHostname, ngmSnapinPath FROM nfsGroupMembers'
            . ' WHERE ngmGroupID=(SELECT sgaStorageGroupID FROM snapinGroupAssoc WHERE sgaSnapinID=:id'
            . ' ORDER BY (sgaPrimary=1) DESC, sgaStorageGroupID LIMIT 1)'
            . ' AND ngmIsMasterNode=1 AND ngmIsEnabled=1 AND ngmServeHttps=1 ORDER BY ngmID',
            [':id' => $id]
        );
    }

    public static function offer(int $id): ?array
    {
        $io = ContentToken::defaultIo();
        foreach (self::nodes($id) as $node) {
            $nodeID = (int)$node['ngmID'];
            $address = trim((string)$node['ngmHostname']);
            if ('' === $address || !Authorization::objectInScope('storagenode', $nodeID)) {
                continue;
            }
            $offer = ContentToken::nodeConnection(new StorageNode($nodeID), $address, $io);
            if (null !== $offer) {
                return ['nodeID' => $nodeID] + $offer;
            }
        }
        return null;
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
            foreach (self::nodes($id) as $node) {
                if ((int)$node['ngmID'] === $nodeID
                    && (null !== $servingNodes || FosTlsPin::isLocalHost(trim((string)$node['ngmHostname'])))
                ) {
                    return [
                        'node' => $nodeID,
                        'file' => basename((string)$current['sFilePath']),
                        'sha512' => (string)$grant['sptHash'],
                        'size' => (int)$grant['sptSize'],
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
        $answer = (new NodeReportClient([]))->send([['op' => 'snapinTransferCheck', 'token' => $token]]);
        $result = $answer[0] ?? [];
        return true === ($result['ok'] ?? false) && is_array($result['grant'] ?? null) ? $result['grant'] : null;
    }

    /** Snapshot and verify the exact bytes that the web process will send. */
    public static function verifiedFile(string $directory, array $grant)
    {
        $name = $grant['file'] ?? '';
        $size = $grant['size'] ?? null;
        $hash = $grant['sha512'] ?? '';
        $directory = trim($directory);
        if (!is_string($name) || basename($name) !== $name || in_array($name, ['', '.', '..'], true)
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
        try {
            if (!ContentEndpoint::confined($source, $prefix, $path)) {
                return false;
            }
            $snapshot = tmpfile();
            if (false === $snapshot) {
                return false;
            }
            try {
                if ($size !== stream_copy_to_stream($source, $snapshot, $size + 1) || !rewind($snapshot)) {
                    return false;
                }
                $digest = hash_init('sha512');
                if ($size !== hash_update_stream($digest, $snapshot)
                    || !hash_equals($hash, hash_final($digest)) || !rewind($snapshot)
                ) {
                    return false;
                }
                $file = $snapshot;
                $snapshot = null;
                return $file;
            } finally {
                if (is_resource($snapshot)) {
                    fclose($snapshot);
                }
            }
        } finally {
            fclose($source);
        }
    }
}
