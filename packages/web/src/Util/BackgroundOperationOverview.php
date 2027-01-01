<?php
/**
 * Catalog and normalized rows for Storage Sync Overview.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;

class BackgroundOperationOverview extends FOGBase
{
    public const ROW_LIMIT = 1000;

    private const COUNT_KEYS = ['queued', 'running', 'completed', 'failed'];

    /**
     * Operation IDs are stable and status codes are local to each operation.
     *
     * @var array<string, class-string<BackgroundOperationProvider>>
     */
    private const PROVIDERS = [
        'remote-image-sync' => RemoteSyncOverview::class,
        'image-verification' => ImageVerificationOverview::class,
        'chunk-index' => ChunkIndexOverview::class,
        'image-archive' => ImageArchiveOverview::class,
        'image-restore' => ImageRestoreOverview::class,
        'storage-node-image-replication' => ImageReplicationOverview::class,
    ];

    /**
     * Return filter metadata for visible operations.
     *
     * @return array
     */
    public static function operations(): array
    {
        $operations = [];
        foreach (self::PROVIDERS as $operation => $provider) {
            if ($provider::allowed()) {
                $operations[$operation] = [
                    'label' => $provider::label(),
                    'states' => $provider::states(),
                ];
            }
        }
        return $operations;
    }

    /**
     * Read the visible providers. A failed read yields no partial snapshot.
     *
     * @return array|null Rows and an overall truncation flag, or null on failure.
     */
    public static function snapshot(): ?array
    {
        try {
            return self::$DB->transaction(static function (): ?array {
                return self::readSnapshot();
            });
        } catch (\PDOException $e) {
            return null;
        }
    }

    private static function readSnapshot(): ?array
    {
        $rows = [];
        $summary = [];
        $truncated = false;
        foreach (self::PROVIDERS as $operation => $provider) {
            if (!$provider::allowed()) {
                continue;
            }
            $snapshot = $provider::snapshot();
            if (null === $snapshot) {
                return null;
            }
            $summary[$operation] = [
                'counts' => ($snapshot['counts'] ?? []) + array_fill_keys(self::COUNT_KEYS, null),
                'nextPlannedCheck' => $snapshot['nextPlannedCheck'] ?? null,
            ];
            foreach ($snapshot['rows'] as $row) {
                $rows[] = ['operation' => $operation] + self::row($row);
            }
            $truncated = $truncated || $snapshot['truncated'];
        }
        return ['rows' => $rows, 'truncated' => $truncated, 'summary' => $summary];
    }

    /**
     * Count native identities over a scoped FROM/WHERE, before the table limit.
     * Providers supply a SQL expression assigning at most one bucket.
     */
    public static function counts(
        string $from,
        string $identity,
        string $bucket,
        array $supported,
        array $params = []
    ): ?array {
        $rows = self::$DB->query(
            "SELECT ($bucket) AS bucket, COUNT(DISTINCT $identity) AS total "
            . $from . ' GROUP BY bucket',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        $counts = array_fill_keys($supported, 0);
        foreach ((array)$rows as $row) {
            if (isset($counts[$row['bucket']])) {
                $counts[$row['bucket']] = (int)$row['total'];
            }
        }
        return $counts;
    }

    /**
     * Build the scope before counting or limiting. A per-object hook may
     * refuse IDs without supplying a list predicate.
     *
     * @param array  $objects Object kind, qualified column and optional SQL
     *                       condition allowing its association to be absent.
     * @param string $from    Joins defining the qualified columns.
     */
    public static function scope(array $objects, string $from): ?array
    {
        $where = [];
        $restricted = false;
        $hasObjectHook = self::$HookManager->hasListeners('OBJECT_SCOPE_CHECK');
        foreach ($objects as $object) {
            [$kind, $id] = $object;
            $scope = Authorization::scopedObjectWhere($kind, $id);
            $mayRefuse = (null === $scope || $hasObjectHook) && Authorization::mayRefuseObject($kind);
            if ($hasObjectHook && $mayRefuse) {
                $ids = self::$DB->query("SELECT DISTINCT $id AS objectID $from WHERE $id > 0")
                    ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                if (self::$DB->error) {
                    return null;
                }
                $hidden = [];
                foreach ((array)$ids as $row) {
                    if (!Authorization::objectInScope($kind, (int)$row['objectID'])) {
                        $hidden[] = (int)$row['objectID'];
                    }
                }
                if ($hidden) {
                    $denied = "$id NOT IN (" . implode(',', $hidden) . ')';
                    $scope = null === $scope ? $denied : "($scope) AND $denied";
                }
            }
            $restricted = $restricted || null !== $scope || $mayRefuse;
            $required = "$id > 0" . (null === $scope ? '' : " AND ($scope)");
            $where[] = isset($object[2]) ? "($required OR ($object[2]))" : "($required)";
        }
        return $restricted ? $where : [];
    }

    /**
     * Apply the common display shape. Optional fields have no default claim
     * about activity, progress or future scheduling. lastAttempt and
     * lastSuccess are 'Y-m-d H:i:s', so that they sort. Their __display keys
     * hold the same times as the viewer reads them.
     *
     * @param array $row Provider values with at least a recorded status.
     *
     * @return array
     */
    private static function row(array $row): array
    {
        $defaults = [
            'source' => null,
            'sourceGroup' => null,
            'configuredSource' => null,
            'destination' => null,
            'configuredPool' => null,
            'group' => null,
            'image' => null,
            'targetImage' => null,
            'sourceGeneration' => null,
            'targetGeneration' => null,
            'status' => 'unknown',
            'progress' => null,
            'message' => null,
            'recordedAt' => null,
            'lastAttempt' => null,
            'lastAttempt__display' => null,
            'lastSuccess' => null,
            'lastSuccess__display' => null,
            'nextRun' => null,
            'requested' => null,
            'automatic' => null,
            'enabled' => null,
            'unreachableSince' => null,
            'sourceError' => null,
        ];
        $values = array_filter(
            array_intersect_key($row, $defaults),
            static function ($value) {
                return '' !== $value;
            }
        );
        return array_replace($defaults, $values);
    }
}
