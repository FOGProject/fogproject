<?php
/**
 * Read-only FOG release information.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Base\FOGPage;
use FOG\Net\FOGURLRequests;

class UpdateInformation
{
    private const API = 'https://api.github.com/repos/FOGProject/fogproject/';
    private const RELEASE_FORMAT = '/\A[0-9]{1,8}\.[0-9]{1,8}\.[0-9]{1,8}(?:\.[0-9]{1,8})?\z/';

    /**
     * Resolve the branch versions used by the native update channels.
     *
     * @param callable $fetch HTTPS text lookup
     *
     * @return array<string, string|null> Empty for unavailable, null for unpublished
     */
    public static function channelVersions(callable $fetch): array
    {
        // System.php contains the release base, which can omit the actual
        // Stable build number. The release tag is the native Stable version.
        $body = $fetch(self::API . 'releases/latest');
        $release = is_string($body) ? json_decode($body, true) : null;
        $tag = $release['tag_name'] ?? null;
        $stable = ($release['target_commitish'] ?? null) === 'stable'
            && is_string($tag) && preg_match(self::RELEASE_FORMAT, $tag)
            ? $tag
            : '';
        $patches = '';
        $patchSource = self::branchVersion($fetch, 'dev-branch');
        if (preg_match('/\A([0-9]+\.[0-9]+\.[0-9]+)(?:\.[0-9]+)?\z/', $patchSource, $parts)) {
            $base = $parts[1];
            // fog-version.sh counts from the release base if it is an
            // ancestor. Older or divergent histories count from master.
            $comparison = self::compareRefs($fetch, $base, 'dev-branch');
            if ($comparison !== null && $comparison['behind_by'] !== 0) {
                $comparison = self::compareRefs($fetch, 'master', 'dev-branch');
            }
            if ($comparison !== null) {
                $patches = $base . '.' . $comparison['ahead_by'];
            }
        }

        return [
            'Stable' => $stable,
            'Patches' => $patches,
            'Beta' => self::betaVersion($fetch),
        ];
    }

    /**
     * Resolve the newest working branch and count commits as fog-version.sh does.
     *
     * @param callable $fetch HTTPS text lookup
     *
     * @return string|null Empty for unavailable, null when no beta is published
     */
    private static function betaVersion(callable $fetch): ?string
    {
        $body = $fetch(self::API . 'git/matching-refs/heads/working-');
        if (!is_string($body)) {
            return '';
        }
        $refs = json_decode($body);
        if (!is_array($refs)) {
            return '';
        }
        if ($refs === []) {
            return null;
        }
        $branches = [];
        foreach ($refs as $ref) {
            $name = $ref->ref ?? null;
            if (is_string($name) && preg_match('/\Arefs\/heads\/(working-[0-9A-Za-z._-]+)\z/', $name, $parts)) {
                $branches[] = $parts[1];
            }
        }
        rsort($branches, SORT_NATURAL);
        $branch = $branches[0] ?? '';
        if (!preg_match('/\Aworking-([0-9]+\.[0-9]+)\z/', $branch, $series)) {
            return '';
        }
        $comparison = self::compareRefs($fetch, 'master', $branch);
        return $comparison === null ? '' : $series[1] . '.0-beta.' . $comparison['ahead_by'];
    }

    /**
     * GitHub's ahead count is the number of commits in the native base..head range.
     *
     * @param callable $fetch HTTPS text lookup
     * @param string   $base  Release base or master
     * @param string   $head  Channel branch
     *
     * @return array{ahead_by: int, behind_by: int}|null
     */
    private static function compareRefs(callable $fetch, string $base, string $head): ?array
    {
        $body = $fetch(self::API . 'compare/' . rawurlencode($base)
            . '...' . rawurlencode($head) . '?per_page=1');
        $data = is_string($body) ? json_decode($body, true) : null;
        $ahead = $data['ahead_by'] ?? null;
        $behind = $data['behind_by'] ?? null;
        return is_int($ahead) && is_int($behind) && $ahead >= 0 && $behind >= 0
            ? ['ahead_by' => $ahead, 'behind_by' => $behind]
            : null;
    }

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
            $version = self::_declaredVersion($fetch($base . $path));
            if ($version !== '') {
                return $version;
            }
        }
        return '';
    }

    /**
     * Read the tracked release constant in the same form as the installer.
     *
     * @param mixed $source System.php source, or a failed read
     *
     * @return string
     */
    private static function _declaredVersion($source): string
    {
        return is_string($source) && preg_match(
            "/^\\s*define\\('FOG_VERSION',\\s*'([0-9A-Za-z.-]{1,64})'\\);/m",
            $source,
            $match
        ) ? $match[1] : '';
    }

    /**
     * The same version convention as downloadfiles() in the installer.
     *
     * @param string $version Installed FOG version
     *
     * @return string
     */
    public static function defaultFosChannel(string $version): string
    {
        return preg_match('/\A[0-9]\.[0-9]\.[0-9]+\z/', $version) ? 'release' : 'latest';
    }

    /**
     * Resolve the exact FOS tag for the web Release selection.
     *
     * @param string $version Installed FOG version
     *
     * @return string The matching release, or the shipped release base on a development build
     */
    public static function fosReleaseTag(string $version): string
    {
        if (self::defaultFosChannel($version) === 'release') {
            return $version;
        }
        $base = self::_declaredVersion(@file_get_contents(dirname(__DIR__) . '/Base/System.php'));
        return self::defaultFosChannel($base) === 'release' ? $base : '';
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
        if (!preg_match(self::RELEASE_FORMAT, $installed) || !preg_match(self::RELEASE_FORMAT, $available)) {
            return null;
        }
        $left = array_pad(array_map('intval', explode('.', $installed)), 4, 0);
        $right = array_pad(array_map('intval', explode('.', $available)), 4, 0);
        return $left <=> $right;
    }

    /**
     * Compare builds in the same version family.
     *
     * @param string $installed        Installed version
     * @param string $installedChannel Installed build channel
     * @param string $available        Published version
     * @param string $channel          Published channel
     *
     * @return int|null Negative if an update is available, null if incomparable
     */
    public static function compareChannel(
        string $installed,
        string $installedChannel,
        string $available,
        string $channel
    ): ?int {
        $left = self::comparisonKey($installed, $installedChannel);
        $right = self::comparisonKey($available, $channel);
        return $left !== null && $right !== null && $left[0] === $right[0]
            ? $left <=> $right
            : null;
    }

    /**
     * Normalize a known build for comparisons in PHP and the version panel.
     * The prefix identifies the family. Fixed-width fields sort numerically.
     *
     * @param string $version A version from a known build
     * @param string $channel The source's version channel
     *
     * @return string|null
     */
    public static function comparisonKey(string $version, string $channel): ?string
    {
        $prefix = 'r';
        if ($channel === 'Beta') {
            if (!preg_match('/\A([0-9]+\.[0-9]+\.[0-9]+)-beta\.([0-9]+)\z/', $version, $parts)) {
                return null;
            }
            $version = $parts[1] . '.' . $parts[2];
            $prefix = 'b';
        } elseif (!in_array($channel, ['Stable', 'Patches'], true)) {
            return null;
        }
        if (!preg_match(self::RELEASE_FORMAT, $version)) {
            return null;
        }
        $fields = array_pad(explode('.', $version), 4, '0');
        return $prefix . sprintf('%08d%08d%08d%08d', ...$fields);
    }

    /**
     * Whether the native version generator recorded an installed build.
     *
     * @return bool
     */
    public static function hasLocalBuild(): bool
    {
        return is_readable(dirname(__DIR__, 2) . '/commons/version.php');
    }

    /**
     * Metadata shared with a paired server. All fields are version information.
     *
     * @param string $directory Configured boot directory
     *
     * @return array
     */
    public static function localVersions(string $directory): array
    {
        $files = [];
        foreach (array_slice(self::installedFos($directory), 0, 100) as $file) {
            $files[] = [
                'name' => $file['name'],
                'role' => $file['role'],
                'version' => $file['kernelVersion'],
                'release' => $file['releaseTag'],
            ];
        }
        return [
            'version' => FOG_VERSION,
            'channel' => FOG_CHANNEL,
            'hasBuild' => self::hasLocalBuild(),
            'files' => $files,
        ];
    }

    /**
     * Validate the pairing response and expose only known, displayable fields.
     *
     * @param string $body Successful paired response body
     *
     * @return array|null
     */
    public static function peerVersions(string $body): ?array
    {
        $data = json_decode($body, true);
        $version = self::peerText($data['version'] ?? null, 64);
        $channel = self::peerText($data['channel'] ?? null, 40);
        if (!preg_match('/\A[0-9A-Za-z][0-9A-Za-z.+_-]*\z/', $version)) {
            return null;
        }
        $files = [];
        $source = $data['files'] ?? null;
        foreach (is_array($source) ? array_slice($source, 0, 100) : [] as $file) {
            $name = self::peerText($file['name'] ?? null, 255);
            $role = $file['role'] ?? null;
            if ($name !== '' && in_array($role, [FOGPage::BOOT_ROLE_KERNEL, FOGPage::BOOT_ROLE_INIT], true)) {
                $files[] = [
                    'name' => $name,
                    'version' => self::peerText($file['version'] ?? null, 256),
                    'release' => self::peerText($file['release'] ?? null, 128),
                ];
            }
        }
        return [
            'version' => $version,
            'channel' => $channel,
            'key' => ($data['hasBuild'] ?? null) === true ? self::comparisonKey($version, $channel) : null,
            'files' => $files,
        ];
    }

    /**
     * Accept bounded text without control characters.
     *
     * @param mixed $value A peer field
     * @param int   $limit Maximum byte length
     *
     * @return string
     */
    private static function peerText($value, int $limit): string
    {
        return is_string($value) && strlen($value) <= $limit && !preg_match('/[\x00-\x1f\x7f]/', $value)
            ? $value
            : '';
    }

    /**
     * List the local FOS boot files using the native read-only inspection.
     *
     * @param string $directory Configured boot file directory
     *
     * @return array
     */
    public static function installedFos(string $directory): array
    {
        $files = $directory !== '' && is_dir($directory) ? @scandir($directory) : false;
        $rows = [];
        foreach ($files ?: [] as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (!is_file($path)) {
                continue;
            }
            $info = FOGPage::bootFileInfo($path, true);
            if (in_array($info['role'], [FOGPage::BOOT_ROLE_KERNEL, FOGPage::BOOT_ROLE_INIT], true)) {
                $rows[] = $info;
            }
        }
        return $rows;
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
