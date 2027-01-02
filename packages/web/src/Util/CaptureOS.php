<?php

namespace FOG\Util;

/**
 * Validate the FOS probe and map its classifications to native imaging OS IDs.
 */
final class CaptureOS
{
    public static function unresolved(string $json, string $disk): bool
    {
        if (strlen($json) > 16384) {
            return false;
        }
        $report = json_decode($json, true, 12);
        return is_array($report)
            && 1 === ($report['schema_version'] ?? null)
            && $disk === ($report['disk'] ?? null)
            && in_array($report['status'] ?? null, ['unknown', 'incomplete', 'ambiguous'], true)
            && is_array($report['candidates'] ?? null)
            && is_array($report['issues'] ?? null);
    }

    /**
     * Return a normalized choice only for a complete report about the selected disk.
     *
     * @return array|null the native OS ID and display metadata
     */
    public static function choice(string $json, string $disk): ?array
    {
        if (strlen($json) > 16384 || !preg_match('~\A/dev/[a-zA-Z0-9._-]+\z~D', $disk)) {
            return null;
        }
        $report = json_decode($json, true, 12);
        if (!is_array($report)
            || 1 !== ($report['schema_version'] ?? null)
            || $disk !== ($report['disk'] ?? null)
            || 'detected' !== ($report['status'] ?? null)
            || [] !== ($report['issues'] ?? null)
            || !isset($report['candidates'])
            || !is_array($report['candidates'])
            || [0] !== array_keys($report['candidates'])
            || !is_array($report['candidates'][0])
        ) {
            return null;
        }
        $os = $report['candidates'][0];
        $name = self::text($os['name'] ?? null, 1024);
        $version = $os['version'] ?? null;
        if (null === $name || (null !== $version && null === self::text($version, 128))) {
            return null;
        }
        if ('linux' === ($os['family'] ?? null)) {
            $id = $os['distribution_id'] ?? null;
            $distribution = self::text($os['distribution'] ?? null, 1024);
            if (!is_string($id) || !preg_match('/\A[a-z0-9._-]{1,48}\z/D', $id) || null === $distribution) {
                return null;
            }
            return [
                'osID' => 50,
                'family' => 'linux',
                'name' => $name,
                'distributionID' => $id,
                'distribution' => $distribution,
                'version' => $version
            ];
        }
        if ('windows' !== ($os['family'] ?? null)) {
            return null;
        }
        $kind = $os['kind'] ?? null;
        $generation = $os['generation'] ?? null;
        $edition = $os['edition_id'] ?? null;
        $product = self::text($os['product_name'] ?? null, 1024);
        $build = $os['build'] ?? null;
        if (!is_string($generation) || !is_string($edition)
            || !preg_match('/\A[a-zA-Z0-9._-]{1,128}\z/D', $edition)
            || !is_int($build) || $build < 1000 || $build > 999999
            || null === $product
        ) {
            return null;
        }
        $clientIDs = ['7' => 5, '8' => 6, '8.1' => 7, '10' => 9, '11' => 10];
        $serverGenerations = [
            'Server 2008 R2', 'Server 2012', 'Server 2012 R2', 'Server 2016',
            'Server 2019', 'Server 2022', 'Server 2025'
        ];
        if ('client' === $kind && isset($clientIDs[$generation])) {
            $id = $clientIDs[$generation];
        } elseif ('server' === $kind && in_array($generation, $serverGenerations, true)) {
            $id = 11;
        } else {
            return null;
        }
        return [
            'osID' => $id,
            'family' => 'windows',
            'name' => $name,
            'kind' => $kind,
            'generation' => $generation,
            'productName' => $product,
            'editionID' => $edition,
            'build' => $build,
            'version' => $version
        ];
    }

    /**
     * Reject invalid UTF-8 and control/format characters in display values.
     */
    private static function text($value, int $maxBytes): ?string
    {
        return is_string($value) && '' !== trim($value) && strlen($value) <= $maxBytes
            && 0 === preg_match('/\p{C}/u', $value) ? $value : null;
    }
}
