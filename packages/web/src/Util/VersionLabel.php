<?php
/**
 * The version as people read it.
 *
 * PHP version 7.4+
 *
 * @category VersionLabel
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * The version as people read it: 1.8.1-Patches, then the date and the commit.
 *
 * FOG_VERSION keeps the build number, because update checks, the API, release
 * names and advisories order builds by it. The web UI shows it in one place,
 * FOG Configuration, so people can check a server against an advisory. Two
 * builds of one line share a label, so show the commit wherever the version of
 * another machine appears.
 *
 * @category VersionLabel
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class VersionLabel
{
    /**
     * The release whose candidate is out. Builds of its working-* branch are
     * the fixes for the next candidate, so they read 1.9.0-RC-Patches and not
     * 1.9.0-Beta. Change it when the first candidate of a release is made.
     * Only the label changes: FOG_VERSION stays 1.9.0-beta.N, which the updater
     * and the version comparison read.
     */
    private const CANDIDATE_RELEASE = '1.9.0';
    private const COMMIT_URL = 'https://github.com/FOGProject/fogproject/commit/';

    /**
     * The version without its build number.
     *
     * A plain release (1.8.1) and a release candidate (1.9.0-RC-2) name one
     * exact build already, so they stay as they are.
     *
     * @param string $version A FOG_VERSION value
     * @param string $channel A FOG_CHANNEL value
     *
     * @return string
     */
    public static function label(string $version, string $channel): string
    {
        if (!preg_match('/\A([0-9]+\.[0-9]+\.[0-9]+)(?:\.[0-9]+|-(beta|feature)\.[0-9]+)\z/', $version, $parts)) {
            return $version;
        }
        $name = isset($parts[2]) ? ucfirst($parts[2]) : $channel;
        if ($name === 'Beta' && $parts[1] === self::CANDIDATE_RELEASE) {
            $name = 'RC-Patches';
        }
        return $name === '' ? $parts[1] : $parts[1] . '-' . $name;
    }

    /**
     * The commit and date of a build.
     *
     * @param string $commit A FOG_COMMIT value
     * @param string $time   A FOG_COMMIT_TIME value
     *
     * @return array{commit: string, date: string} Both empty when unknown
     */
    public static function build(string $commit, string $time): array
    {
        if (!preg_match('/\A[0-9a-f]{40}\z/', $commit) || !preg_match('/\A[0-9]{1,11}\z/', $time)) {
            return ['commit' => '', 'date' => ''];
        }
        return ['commit' => $commit, 'date' => gmdate('Y-m-d', (int)$time)];
    }

    /**
     * The label of a build, its date, and a link to its commit.
     *
     * @param string $version A FOG_VERSION value
     * @param string $channel A FOG_CHANNEL value
     * @param string $commit  A FOG_COMMIT value
     * @param string $time    A FOG_COMMIT_TIME value
     *
     * @return string HTML
     */
    public static function html(string $version, string $channel, string $commit, string $time): string
    {
        $html = \Initiator::e(self::label($version, $channel));
        $build = self::build($commit, $time);
        if ($build['commit'] === '') {
            return $html;
        }
        return $html . ' &middot; ' . $build['date'] . ' &middot; ' . _('Commit')
            . ' <a href="' . self::COMMIT_URL . $build['commit']
            . '" target="_blank" rel="noopener noreferrer"><code>'
            . substr($build['commit'], 0, 10) . '</code></a>';
    }

    /**
     * This server's version, as html() writes it.
     *
     * @return string HTML
     */
    public static function installedHtml(): string
    {
        return self::html(FOG_VERSION, FOG_CHANNEL, (string)FOG_COMMIT, (string)FOG_COMMIT_TIME);
    }
}
