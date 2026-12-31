<?php
/**
 * Read-only FOG release information.
 *
 * PHP version 7.4+
 *
 * @category UpdateInformation
 * @package  FOGProject
 * @author   placix <placix@users.noreply.github.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGPage;
use FOG\Net\FOGURLRequests;

/**
 * Read-only FOG release information.
 *
 * @category UpdateInformation
 * @package  FOGProject
 * @author   placix <placix@users.noreply.github.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UpdateInformation
{
    private const CACHE_TTL = 900;
    private const API = 'https://api.github.com/repos/FOGProject/fogproject/';
    /**
     * Where the Beta count starts, the 1.6.0 release commit. The same value as
     * beta_base in .githooks/lib/fog-version.sh, which says why it never moves.
     */
    public const BETA_BASE = 'e445a422e9512ffe1a8e8ab57490dde1165f7de5';
    /**
     * The FOG_CHANNEL value of a release candidate (.githooks/lib/fog-version.sh).
     */
    private const CANDIDATE = 'Release Candidate';
    /**
     * What follows the prefix in the branch name of each line that has versions.
     */
    private const BRANCH_FORMATS = [
        'working-' => '[0-9]+\.[0-9]+',
        'rc-' => '[0-9]+(?:\.[0-9]+)+',
    ];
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
            $comparison = self::_compareRefs($fetch, $base, 'dev-branch');
            if ($comparison !== null && $comparison['behind_by'] !== 0) {
                $comparison = self::_compareRefs($fetch, 'master', 'dev-branch');
            }
            if ($comparison !== null) {
                $patches = $base . '.' . $comparison['ahead_by'];
            }
        }

        return [
            'Stable' => $stable,
            'Patches' => $patches,
            self::CANDIDATE => self::_candidateVersion($fetch),
            'Beta' => self::_betaVersion($fetch),
        ];
    }

    /**
     * The newest commit of each update channel.
     *
     * The page shows no build number, so the commit says which build a channel
     * offers. One request lists every branch.
     *
     * @param callable $fetch HTTPS text lookup
     *
     * @return array<string, string> Channel to commit; a channel can be absent
     */
    public static function channelCommits(callable $fetch): array
    {
        $body = $fetch(self::API . 'git/matching-refs/heads/');
        $refs = is_string($body) ? json_decode($body, true) : null;
        $heads = [];
        foreach (is_array($refs) ? $refs : [] as $ref) {
            $sha = $ref['object']['sha'] ?? null;
            if (is_string($ref['ref'] ?? null) && is_string($sha) && preg_match('/\A[0-9a-f]{40}\z/', $sha)) {
                $heads[$ref['ref']] = $sha;
            }
        }
        $names = array_keys($heads);
        return array_filter([
            'Stable' => $heads['refs/heads/stable'] ?? '',
            'Patches' => $heads['refs/heads/dev-branch'] ?? '',
            self::CANDIDATE => $heads['refs/heads/' . self::_newestName($names, 'rc-')] ?? '',
            'Beta' => $heads['refs/heads/' . self::_newestName($names, 'working-')] ?? '',
        ]);
    }

    /**
     * Return a cached value, or load it and cache it when it is usable.
     *
     * The cache is a JSON file in FOG_CACHE_DIR, which is world-writable, so
     * it is never an included PHP file. It is read through OwnedFile::read(),
     * which refuses a symlink and a file of another user. A payload dated in
     * the future or older than the TTL is a miss. A value the check refuses,
     * such as a failed lookup, is returned but never stored, and a stored value
     * the check refuses is a miss.
     *
     * @param string   $key       Names the value
     * @param callable $load      Returns a JSON-encodable value
     * @param callable $cacheable Receives a value, returns whether to keep it
     *
     * @return mixed
     */
    public static function cached(string $key, callable $load, callable $cacheable)
    {
        if (!defined('FOG_CACHE_DIR') || !is_dir(FOG_CACHE_DIR)) {
            return $load();
        }
        $file = FOG_CACHE_DIR . DIRECTORY_SEPARATOR . 'update-information.' . hash('sha256', $key) . '.json';
        $now = time();
        clearstatcache(true, $file);
        $raw = OwnedFile::read($file);
        $payload = $raw === null ? null : json_decode($raw, true);
        if (is_array($payload)
            && isset($payload['ts'])
            && array_key_exists('data', $payload)
            && is_int($payload['ts'])
            && $payload['ts'] <= $now
            && ($now - $payload['ts']) < self::CACHE_TTL
            && $cacheable($payload['data'])
        ) {
            return $payload['data'];
        }
        $value = $load();
        if (!$cacheable($value)) {
            return $value;
        }
        $json = json_encode(['ts' => $now, 'data' => $value]);
        if ($json === false) {
            return $value;
        }
        $tmp = $file . '.' . getmypid() . '.' . mt_rand() . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            @unlink($tmp);
            return $value;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
        return $value;
    }

    /**
     * Count the commits of the newest working branch as fog-version.sh does.
     *
     * @param callable $fetch HTTPS text lookup
     *
     * @return string|null Empty for unavailable, null when no beta is published
     */
    private static function _betaVersion(callable $fetch): ?string
    {
        $branch = self::_newestBranch($fetch, 'working-');
        if ($branch === null || $branch === '') {
            return $branch;
        }
        $comparison = self::_compareRefs($fetch, self::BETA_BASE, $branch);
        return $comparison === null
            ? ''
            : substr($branch, strlen('working-')) . '.0-beta.' . $comparison['ahead_by'];
    }

    /**
     * The version of the newest release candidate, which is in its System.php.
     *
     * After the final release the branch can hold that release until it is
     * deleted. Then no candidate is published.
     *
     * @param callable $fetch HTTPS text lookup
     *
     * @return string|null Empty for unavailable, null when no candidate is published
     */
    private static function _candidateVersion(callable $fetch): ?string
    {
        $branch = self::_newestBranch($fetch, 'rc-');
        if ($branch === null || $branch === '') {
            return $branch;
        }
        $version = self::branchVersion($fetch, $branch);
        return preg_match(self::RELEASE_FORMAT, $version) ? null : $version;
    }

    /**
     * The newest branch of a line, such as working-1.9 or rc-1.9.0.
     *
     * @param callable $fetch  HTTPS text lookup
     * @param string   $prefix A key of BRANCH_FORMATS
     *
     * @return string|null Empty for unavailable, null when there is no branch
     */
    private static function _newestBranch(callable $fetch, string $prefix): ?string
    {
        $body = $fetch(self::API . 'git/matching-refs/heads/' . $prefix);
        $refs = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($refs) || isset($refs['message'])) {
            return '';
        }
        return $refs === [] ? null : self::_newestName(array_column($refs, 'ref'), $prefix);
    }

    /**
     * The newest branch of a line in a list of refs.
     *
     * Only a plain name counts. A name such as working-1.9-hotfix must not
     * outrank it in the sort.
     *
     * @param array  $refs   Full ref names
     * @param string $prefix A key of BRANCH_FORMATS
     *
     * @return string Empty when no name fits
     */
    private static function _newestName(array $refs, string $prefix): string
    {
        $names = preg_grep(
            '#\Arefs/heads/' . $prefix . self::BRANCH_FORMATS[$prefix] . '\z#',
            array_filter($refs, 'is_string')
        );
        rsort($names, SORT_NATURAL);
        return substr($names[0] ?? '', strlen('refs/heads/'));
    }

    /**
     * GitHub's ahead count is the number of commits in the native base..head range.
     *
     * @param callable $fetch HTTPS text lookup
     * @param string   $base  Release tag or fixed base commit
     * @param string   $head  Channel branch
     *
     * @return array{ahead_by: int, behind_by: int}|null
     */
    private static function _compareRefs(callable $fetch, string $base, string $head): ?array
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
     * The command that updates a server to a channel, for the admin to run.
     *
     * Stable takes the FOS release of the same version. The other channels
     * are ahead of the last FOS release, so they take the latest FOS build.
     *
     * @param string $channel Stable, Patches, Release Candidate or Beta
     *
     * @return string
     */
    public static function updateCommand(string $channel): string
    {
        return './updatefog.sh --channel ' . ($channel === self::CANDIDATE ? 'rc' : strtolower($channel))
            . ' --fos-channel ' . ($channel === 'Stable' ? 'release' : 'latest') . ' -y';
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
     * A server on a release candidate is also compared with the releases. A
     * server on a release is never compared with a candidate, so a candidate
     * is not offered to it as an update. showPeer() in fog.about.home.js has
     * the same rule for a remote server.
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
        if ($left === null || $right === null
            || ($left[0] !== $right[0] && $left[0] . $right[0] !== 'cr')
        ) {
            return null;
        }
        // Not <=> on the strings: PHP compares two strings of digits as numbers.
        return strcmp(substr($left, 1), substr($right, 1)) <=> 0;
    }

    /**
     * Normalize a known build for comparisons in PHP and the version panel.
     * The prefix identifies the family: r for a release, c for a candidate and
     * b for a beta. Fixed-width fields sort numerically. The end of the key puts
     * 1.9.0-RC-2 before 1.9.0 and after each older release.
     *
     * @param string $version A version from a known build
     * @param string $channel The source's version channel
     *
     * @return string|null
     */
    public static function comparisonKey(string $version, string $channel): ?string
    {
        $prefix = 'r';
        $end = '~';
        if ($channel === 'Beta') {
            if (!preg_match('/\A([0-9]+\.[0-9]+\.[0-9]+)-beta\.([0-9]+)\z/', $version, $parts)) {
                return null;
            }
            $version = $parts[1] . '.' . $parts[2];
            $prefix = 'b';
        } elseif ($channel === self::CANDIDATE
            && preg_match('/\A([0-9]+\.[0-9]+\.[0-9]+)-RC-([0-9]{1,8})\z/', $version, $parts)
        ) {
            $version = $parts[1];
            $prefix = 'c';
            $end = sprintf('-%08d', $parts[2]);
        } elseif (!in_array($channel, ['Stable', 'Patches', self::CANDIDATE], true)) {
            return null;
        }
        if (!preg_match(self::RELEASE_FORMAT, $version)) {
            return null;
        }
        $fields = array_pad(explode('.', $version), 4, '0');
        return $prefix . sprintf('%08d%08d%08d%08d', ...$fields) . $end;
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
            'commit' => FOG_COMMIT,
            'commitTime' => FOG_COMMIT_TIME,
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
        $version = self::_peerText($data['version'] ?? null, 64);
        $channel = self::_peerText($data['channel'] ?? null, 40);
        if (!preg_match('/\A[0-9A-Za-z][0-9A-Za-z.+_-]*\z/', $version)) {
            return null;
        }
        $files = [];
        $source = $data['files'] ?? null;
        foreach (is_array($source) ? array_slice($source, 0, 100) : [] as $file) {
            $name = self::_peerText($file['name'] ?? null, 255);
            $role = $file['role'] ?? null;
            if ($name !== '' && in_array($role, [FOGPage::BOOT_ROLE_KERNEL, FOGPage::BOOT_ROLE_INIT], true)) {
                $files[] = [
                    'name' => $name,
                    'version' => self::_peerText($file['version'] ?? null, 256),
                    'release' => self::_peerText($file['release'] ?? null, 128),
                ];
            }
        }
        return [
            'version' => $version,
            'channel' => $channel,
            'label' => VersionLabel::label($version, $channel),
            // Both empty for a server on a release that does not send them.
            'build' => VersionLabel::build(
                self::_peerText($data['commit'] ?? null, 40),
                self::_peerText($data['commitTime'] ?? null, 11)
            ),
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
    private static function _peerText($value, int $limit): string
    {
        return is_string($value) && strlen($value) <= $limit && !preg_match('/[\x00-\x1f\x7f]/', $value)
            ? $value
            : '';
    }

    /**
     * List the local FOS boot files.
     *
     * @param string $directory Configured boot file directory
     * @param bool   $readOnly  inspect only. false also reads a missing
     *                          release tag and stores it, for a page of
     *                          this server
     *
     * @return array
     */
    public static function installedFos(string $directory, bool $readOnly = true): array
    {
        $files = $directory !== '' && is_dir($directory) ? @scandir($directory) : false;
        $rows = [];
        foreach ($files ?: [] as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (!is_file($path)) {
                continue;
            }
            $info = FOGPage::bootFileInfo($path, $readOnly);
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
            // 10 seconds matches the FOS catalog fetch (RouteSystem::_fosCatalog()).
            // A compare response is 670-950 KB plain and about 250 KB gzipped,
            // so accept any encoding curl supports.
            CURLOPT_TIMEOUT => 10,
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_FAILONERROR => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = $requests->execute()[0] ?? null;
        return is_string($response) ? $response : null;
    }
}
