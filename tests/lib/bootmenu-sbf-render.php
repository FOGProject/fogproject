<?php
/**
 * Renders one boot-menu scenario with a fixed answer from SiteBootFiles.
 *
 * tests/bootmenu-site-boot-files.test.php runs this as a child process. It
 * declares a stand-in for FOG\Net\SiteBootFiles, then hands over to
 * bootmenu-render.php, which loads the real class only when none is declared.
 * The real selector has its own test (tests/site-boot-files-pick.test.php).
 * What the menus do with an answer is the thing under test here, so the
 * answer comes from the scenario:
 *
 *   sbfPick  [nodeID, base] the node pick() returns; absent means null
 *   sbfLog   a file; every pick() call appends its arguments as one JSON line
 *
 * Usage: php bootmenu-sbf-render.php <scenario-json> <path-to-menu-class.php>
 */

namespace FOG\Net;

/**
 * A fixed-answer stand-in for the real selector.
 */
final class SiteBootFiles
{
    const HTTPS_V6 = false;

    /**
     * Records the call and answers what the scenario says.
     *
     * @param string   $ip     the client address
     * @param string   $scheme http or https
     * @param string[] $files  the files asked for
     * @param array    $io     unused
     * @param \FOG\Items\Host|null $Host the host the menu knows (#2959)
     *
     * @return array|null
     */
    public static function pick(
        string $ip,
        string $scheme,
        array $files,
        array $io = [],
        ?\FOG\Items\Host $Host = null
    ): ?array {
        $scenario = json_decode((string)$GLOBALS['argv'][1], true);
        if (!empty($scenario['sbfLog'])) {
            $line = ['ip' => $ip, 'scheme' => $scheme, 'files' => $files];
            // Only when the scenario asks (`sbfLogHost`), so the other
            // tests' log lines are unchanged.
            if (!empty($scenario['sbfLogHost']) && null !== $Host) {
                $line['hostScope'] = (int)$Host->get('siteScopeID');
            }
            file_put_contents(
                $scenario['sbfLog'],
                json_encode($line) . "\n",
                FILE_APPEND
            );
        }
        if (empty($scenario['sbfPick'])) {
            return null;
        }
        return [
            'nodeID' => (int)$scenario['sbfPick'][0],
            'base' => (string)$scenario['sbfPick'][1],
        ];
    }

    /**
     * The WinPE media pick (#2914): records the call and answers what the
     * scenario's sbfWinpePick says, [nodeID, base].
     *
     * @param string $ip     the client address
     * @param string $scheme http or https
     * @param int    $id     the winpeMedia id
     * @param array  $io     the seams the menu hands over
     *
     * @return array|null
     */
    public static function pickWinpe(string $ip, string $scheme, int $id, array $io = []): ?array
    {
        $scenario = json_decode((string)$GLOBALS['argv'][1], true);
        // The menu's scope seam, as the real selector calls it, so the log
        // shows how many times the scopes were read by now.
        $io['scope']($ip);
        if (!empty($scenario['sbfLog'])) {
            file_put_contents(
                $scenario['sbfLog'],
                json_encode([
                    'ip' => $ip,
                    'scheme' => $scheme,
                    'winpe' => $id,
                    'scopeReads' => \FOG\NetworkScopeManager::$allReads,
                ]) . "\n",
                FILE_APPEND
            );
        }
        if (empty($scenario['sbfWinpePick'])) {
            return null;
        }
        return [
            'nodeID' => (int)$scenario['sbfWinpePick'][0],
            'base' => (string)$scenario['sbfWinpePick'][1],
        ];
    }

    /**
     * The WinPE file name, as the real builder writes it. The real one has
     * its own check in tests/site-boot-files-winpe-name.test.php.
     *
     * @param int    $id  the winpeMedia id
     * @param string $key bcd, sdi or wim
     *
     * @return string
     */
    public static function winpeFileName(int $id, string $key): string
    {
        return 'winpe/' . $id . '/' . \FOG\Util\WinpeStore::FILENAMES[$key];
    }

    /**
     * The URL path of a WinPE file name: its characters need no encoding.
     *
     * @param mixed $name the file name
     *
     * @return string|null
     */
    public static function urlPath($name): ?string
    {
        return is_string($name) ? $name : null;
    }

    /**
     * Splits a WinPE file name. Never reached by a menu.
     *
     * @param mixed $name the file name
     *
     * @return array|null
     */
    public static function winpeName($name): ?array
    {
        return self::_unreachable();
    }

    /**
     * The per-boot log line, as the real class writes it. The real helper
     * has its own check in tests/site-boot-files-pick.test.php.
     *
     * @param array  $pick nodeID and base
     * @param string $ip   the client address
     *
     * @return void
     */
    public static function logPick(array $pick, string $ip): void
    {
        error_log(
            sprintf(
                'FOG site boot files: node %d serves %s over %s',
                $pick['nodeID'],
                $ip,
                0 === strpos((string)$pick['base'], 'https') ? 'https' : 'http'
            )
        );
    }

    /**
     * Never reached by a menu. They are declared so that static analysis,
     * which sees this class in place of the real one, finds the real
     * signatures that the other SiteBootFiles tests call.
     *
     * @throws \LogicException always
     *
     * @return mixed
     */
    private static function _unreachable()
    {
        throw new \LogicException('not used by a boot menu');
    }

    /**
     * @param mixed $name the file name
     *
     * @return bool
     */
    public static function validName($name): bool
    {
        return (bool)self::_unreachable();
    }

    /**
     * @param string $scheme  http or https
     * @param string $host    the node address
     * @param string $webroot the node web root
     *
     * @return string|null
     */
    public static function nodeBase(string $scheme, string $host, string $webroot): ?string
    {
        return self::_unreachable();
    }

    /**
     * @return int
     */
    public static function window(): int
    {
        return (int)self::_unreachable();
    }

    /**
     * @param int[]    $nodeIDs the node ids
     * @param string[] $files   the files
     * @param array    $io      seams
     *
     * @return int[]|null
     */
    public static function readyNodeIDs(array $nodeIDs, array $files, array $io = []): ?array
    {
        return self::_unreachable();
    }

    /**
     * @param int[] $nodeIDs the node ids
     *
     * @return array
     */
    public static function nodeRows(array $nodeIDs): array
    {
        return (array)self::_unreachable();
    }

    /**
     * @param mixed $pin the stored pin
     *
     * @return string
     */
    public static function normalizePin($pin): string
    {
        return (string)self::_unreachable();
    }

    /**
     * Never reached: only the Location plugin calls it.
     *
     * @param object $node a node record
     *
     * @return bool
     */
    public static function httpsEligible($node): bool
    {
        return false;
    }

    /**
     * Follows the scheme the scenario fetched the menu with.
     *
     * @param array $io unused
     *
     * @return bool
     */
    public static function isHttpsBoot(array $io = []): bool
    {
        return 'https' === \FOG\Base\FOGBase::$httpproto;
    }
}

require __DIR__ . '/bootmenu-render.php';
