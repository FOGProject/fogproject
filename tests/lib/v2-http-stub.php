<?php
/**
 * The HTTP client of a v2 child request: GitHub and a storage node, from a
 * file, with no network.
 *
 * The parent writes a JSON file and names it in V2F_HTTP:
 *
 * - `online`: whether a port of a node answers;
 * - `github`, `node`: [status, body text]. A status of 0 is a failed request;
 * - `routerRead`: the client reads the router's data first, as the proxy
 *   settings lookup of the real one does.
 *
 * Each call adds one line to <file>.log.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * The stub of FOGURLRequests.
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class V2fHttp
{
    /**
     * The file of the answers.
     *
     * @var string
     */
    private $_file;

    /**
     * @param string $file The file of the answers.
     */
    public function __construct($file)
    {
        $this->_file = $file;
    }

    /**
     * @param string $url     The address.
     * @param int    $timeout The wait.
     * @param int    $port    The port.
     *
     * @return array
     */
    public function isAvailable($url, $timeout = 30, $port = -1)
    {
        $this->_log("probe $url $port");

        return [(bool)($this->_config()['online'] ?? true)];
    }

    /**
     * @param string        $url      The address.
     * @param string        $method   The method.
     * @param mixed         $data     Unused.
     * @param bool          $json     Unused.
     * @param mixed         $auth     Unused.
     * @param callable|bool $callback Gets the answer and the status.
     * @param mixed         $file     Unused.
     * @param int|bool      $timeout  The wait.
     *
     * @return array
     */
    public function process($url, $method = 'GET', $data = null, $json = false, $auth = false, $callback = false, $file = false, $timeout = false)
    {
        $config = $this->_config();
        $this->_log("$method $url " . var_export($timeout, true));
        if (!empty($config['routerRead'])) {
            \FOG\Router\Route::getData();
        }
        $side = false !== strpos($url, 'api.github.com') ? 'github' : 'node';
        list($status, $body) = $config[$side] ?? [0, ''];
        $output = 0 === $status ? false : $body;
        if ($callback) {
            call_user_func($callback, $output, $status, $url);
        }

        return [$output];
    }

    /** @return array The answers the parent wrote. */
    private function _config()
    {
        return (array)json_decode((string)file_get_contents($this->_file), true);
    }

    /**
     * @param string $line What was asked.
     *
     * @return void
     */
    private function _log($line)
    {
        file_put_contents($this->_file . '.log', $line . "\n", FILE_APPEND);
    }
}

/**
 * The releases of FOS the v2 walks read: six kernel rows, four initrd rows and
 * the rows that are left out.
 *
 * @return string The body GitHub answers.
 */
function v2fReleases()
{
    $release = static function ($name, $tag, $kernel, array $assets) {
        $rows = [];
        foreach ($assets as list($asset, $id, $size, $created, $under)) {
            $rows[] = [
                'name' => $asset,
                'id' => $id,
                'size' => $size,
                'created_at' => $created,
                'browser_download_url' => 'https://github.com/FOGProject/fos/releases/download/' . ($under ?: $tag) . '/' . $asset,
            ];
        }

        return [
            'name' => $name,
            'tag_name' => $tag,
            'body' => "Linux kernel $kernel \r\nBuildroot 2025.02\r\n",
            'assets' => $rows,
        ];
    };
    $a = static function ($asset, $id, $size, $created, $under = '') {
        return [$asset, $id, $size, $created, $under];
    };
    $first = '2026-01-01T10:00:00Z';

    return (string)json_encode([
        $release('FOG 1.5.10 kernels', '20260101-000001', '6.6.1', [
            $a('bzImage', 101, 1000, $first), $a('arm_Image', 102, 3000, $first),
            $a('bzImage32', 103, 2000, $first), $a('init.xz', 104, 500, $first),
        ]),
        $release('Latest', '20260202-000002', '6.12.5', [
            $a('bzImage', 201, 5000, '2026-02-02T10:00:00Z'), $a('init.xz', 202, 600, '2026-02-02T10:00:00Z'),
        ]),
        $release('Experimental %_test', '20260303-000003', '6.18.0', [
            $a('bzImage', 301, 4000, '2026-03-03T10:00:00Z'), $a('init.xz', 302, 700, '2026-03-03T10:00:00Z'),
        ]),
        $release('Nightly Build', '20260404-000004', '6.18.1', [
            $a('bzImage', 401, 4500, '2026-04-04T10:00:00Z'), $a('init.xz', 402, 800, '2026-04-04T10:00:00Z'),
        ]),
        // Each of these is left out.
        $release('id is text', '20260501-000001', '6.0', [$a('bzImage', '501', 1, $first)]),
        $release('no size', '20260501-000002', '6.0', [$a('bzImage', 502, null, $first)]),
        $release('no date', '20260501-000003', '6.0', [$a('bzImage', 503, 1, 'not a date')]),
        $release('other tag', '20260501-000004', '6.0', [$a('bzImage', 504, 1, $first, '20260101-000001')]),
    ]);
}
