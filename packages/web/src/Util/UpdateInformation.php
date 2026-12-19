<?php
/**
 * Read-only FOG release information.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Net\FOGURLRequests;

class UpdateInformation
{
    /**
     * Read the version from the same upstream source as FOGUpdater.
     *
     * @param callable $fetch HTTPS text lookup
     * @param string   $branch Upstream release branch
     *
     * @return string
     */
    public static function branchVersion(callable $fetch, string $branch): string
    {
        $base = 'https://raw.githubusercontent.com/FOGProject/fogproject/'
            . rawurlencode($branch) . '/packages/web/';
        foreach (['src/Base/System.php', 'lib/fog/system.class.php'] as $path) {
            $source = $fetch($base . $path);
            if (is_string($source) && preg_match(
                "/^\\s*define\\('FOG_VERSION',\\s*'([0-9A-Za-z.-]{1,64})'\\);/m",
                $source,
                $match
            )) {
                return $match[1];
            }
        }
        return '';
    }

    /**
     * Compare release versions, treating a missing fourth component as zero.
     *
     * @param string $installed Installed version
     * @param string $available Published version
     *
     * @return int|null Negative if an update is available, null if incomparable
     */
    public static function compareRelease(string $installed, string $available): ?int
    {
        $format = '/\A[0-9]{1,8}\.[0-9]{1,8}\.[0-9]{1,8}(?:\.[0-9]{1,8})?\z/';
        if (!preg_match($format, $installed) || !preg_match($format, $available)) {
            return null;
        }
        $left = array_pad(array_map('intval', explode('.', $installed)), 4, 0);
        $right = array_pad(array_map('intval', explode('.', $available)), 4, 0);
        return $left <=> $right;
    }

    /**
     * Fetch public release metadata using FOG's configured outbound HTTP client.
     *
     * @param string $url A fixed upstream HTTPS URL
     *
     * @return string|null
     */
    public static function fetchUpstream(string $url): ?string
    {
        $requests = new FOGURLRequests();
        $requests->get($url, null, [
            CURLOPT_USERAGENT => 'FOG Update Information',
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_FAILONERROR => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = $requests->execute()[0] ?? null;
        return is_string($response) ? $response : null;
    }
}
