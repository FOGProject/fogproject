<?php
/**
 * Catalog and normalized rows for Storage Sync Overview.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

class BackgroundOperationOverview
{
    public const ROW_LIMIT = 1000;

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
        $rows = [];
        $truncated = false;
        foreach (self::PROVIDERS as $operation => $provider) {
            if (!$provider::allowed()) {
                continue;
            }
            $snapshot = $provider::snapshot();
            if (null === $snapshot) {
                return null;
            }
            foreach ($snapshot['rows'] as $row) {
                $rows[] = ['operation' => $operation] + self::row($row);
            }
            $truncated = $truncated || $snapshot['truncated'];
        }
        return ['rows' => $rows, 'truncated' => $truncated];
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
