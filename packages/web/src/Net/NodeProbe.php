<?php
/**
 * Asks a set of storage nodes whether they are up and how much space is free.
 *
 * PHP version 7.4+
 *
 * @category NodeProbe
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Base\FOGBase;

/**
 * Asks a set of storage nodes whether they are up and how much space is free.
 *
 * ADR 0067 D8. All nodes are asked at the same time, with one deadline for the
 * whole set. FOGURLRequests is not used here: it follows redirects, has no
 * size limit, and its SSH check asks one node after the other.
 *
 * The request is signed with the node's own key, as every node request is. So
 * it goes only to the address of that node: no redirect, no proxy, and an
 * address that a URL would read as something else is not asked. The answer
 * holds node IDs only. No name and no address leaves this class.
 *
 * @category NodeProbe
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class NodeProbe extends FOGBase
{
    /**
     * The part of the deadline that HTTP may use. The rest is for SSH.
     *
     * @var float
     */
    const HTTP_SHARE = 0.67;
    /**
     * The most bytes read of one answer. A real one has under 100.
     *
     * @var int
     */
    const MAX_BYTES = 16384;
    /**
     * More curl options. Only a test sets it, to map a node's port to a
     * local one (CURLOPT_CONNECT_TO).
     *
     * @var array
     */
    public static $extra = [];
    /**
     * Asks every node.
     *
     * @param array $nodes   Node ID => ['address' =>, 'path' =>,
     *                       'sshPort' =>, 'external' => bool].
     * @param float $seconds The deadline for the whole set.
     *
     * @return array Node ID => ['up' => bool, 'free' => int|null], for each
     *               node given.
     */
    public static function ask(array $nodes, $seconds)
    {
        $answers = [];
        $open = [];
        $bodies = [];
        $deadline = hrtime(true) / 1e9 + (float)$seconds;
        $multi = curl_multi_init();
        foreach ($nodes as $id => $node) {
            $answers[$id] = ['up' => false, 'free' => null];
            $url = self::_url($node);
            if ('' === $url) {
                continue;
            }
            $curl = $node['external']
                ? self::_ssh($node, $seconds)
                : self::_http($url, $seconds * self::HTTP_SHARE, $bodies, $id);
            curl_multi_add_handle($multi, $curl);
            $open[] = ['curl' => $curl, 'id' => $id, 'ssh' => (bool)$node['external']];
        }
        while (count($open) > 0) {
            curl_multi_exec($multi, $running);
            while ($done = curl_multi_info_read($multi)) {
                foreach ($open as $key => $request) {
                    if ($request['curl'] !== $done['handle']) {
                        continue;
                    }
                    unset($open[$key]);
                    $id = $request['id'];
                    $status = (int)curl_getinfo($done['handle'], CURLINFO_RESPONSE_CODE);
                    curl_multi_remove_handle($multi, $done['handle']);
                    if ($request['ssh']) {
                        $answers[$id]['up'] = CURLE_OK === $done['result'];
                        break;
                    }
                    if ($status > 0) {
                        $answers[$id]['up'] = true;
                        if (200 === $status && CURLE_OK === $done['result']) {
                            $answers[$id]['free'] = self::freeBytes((string)($bodies[$id] ?? ''));
                        }
                        break;
                    }
                    // No HTTP answer: a node with only SSH is up too.
                    $left = $deadline - hrtime(true) / 1e9;
                    if ($left > 0) {
                        $curl = self::_ssh($nodes[$id], $left);
                        curl_multi_add_handle($multi, $curl);
                        $open[] = ['curl' => $curl, 'id' => $id, 'ssh' => true];
                    }
                    break;
                }
            }
            $left = $deadline - hrtime(true) / 1e9;
            if ($left <= 0) {
                break;
            }
            if (count($open) > 0 && -1 === curl_multi_select($multi, min(0.1, $left))) {
                usleep(1000);
            }
        }
        // What is still open at the deadline did not answer.
        foreach ($open as $request) {
            curl_multi_remove_handle($multi, $request['curl']);
        }
        curl_multi_close($multi);

        return $answers;
    }
    /**
     * The free bytes in an answer of status/freespace.php.
     *
     * An error answer carries free: 0, which is not a full disk.
     *
     * @param string $body The answer.
     *
     * @return int|null Null when it holds no free space.
     */
    public static function freeBytes($body)
    {
        $data = json_decode($body, true);
        if (!is_array($data) || !empty($data['error'])) {
            return null;
        }
        $free = $data['free'] ?? null;

        return is_int($free) && $free >= 0 ? $free : null;
    }
    /**
     * The free space URL of a node.
     *
     * The same path that the dashboard asks. '' when the address is not a
     * plain host: 'a@b' or 'a/b' would send the signature to another host.
     *
     * @param array $node The node.
     *
     * @return string
     */
    private static function _url(array $node)
    {
        $host = self::urlHost($node['address']);
        $url = sprintf(
            '%s://%s/fog/status/freespace.php?path=%s',
            self::$httpproto,
            $host,
            // Encoded: a '+' in base64 reads as a space in a query.
            rawurlencode(base64_encode((string)$node['path']))
        );
        $parts = parse_url($url);
        if ('' === $host
            || false === filter_var($url, FILTER_VALIDATE_URL)
            || !is_array($parts)
            || $host !== ($parts['host'] ?? '')
            || isset($parts['port'])
            || isset($parts['user'])
        ) {
            return '';
        }

        return $url;
    }
    /**
     * The options both requests share.
     *
     * @param float $seconds The time limit.
     *
     * @return array
     */
    private static function _common($seconds)
    {
        $limit = max(1, (int)round($seconds * 1000));

        return self::$extra + [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // '' turns off a proxy from the environment as well.
            CURLOPT_PROXY => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => $limit,
            CURLOPT_TIMEOUT_MS => $limit
        ]
        // PHP 8.3: do not wait for a slow name lookup when the handle closes.
        + (defined('CURLOPT_QUICK_EXIT') ? [constant('CURLOPT_QUICK_EXIT') => 1] : []);
    }
    /**
     * A signed request for the free space of a node.
     *
     * @param string     $url     The URL.
     * @param float      $seconds The time limit.
     * @param array      $bodies  Node ID => the body, filled as it arrives.
     * @param int|string $id      The node ID.
     *
     * @return resource A curl handle, which is an object from PHP 8.0 on.
     */
    private static function _http($url, $seconds, array &$bodies, $id)
    {
        $bodies[$id] = '';
        $curl = curl_init($url);
        curl_setopt_array(
            $curl,
            self::_common($seconds) + FOGURLRequests::NODE_TLS_OPTIONS + [
                CURLOPT_HTTPHEADER => self::nodeSignatureHeaders($url, 'GET'),
                CURLOPT_WRITEFUNCTION => static function ($curl, $data) use (&$bodies, $id) {
                    // A short count ends the transfer.
                    if (strlen($bodies[$id]) + strlen($data) > self::MAX_BYTES) {
                        return 0;
                    }
                    $bodies[$id] .= $data;

                    return strlen($data);
                }
            ]
        );

        return $curl;
    }
    /**
     * A connection to the SSH port of a node. It sends nothing.
     *
     * @param array $node    The node.
     * @param float $seconds The time limit.
     *
     * @return resource A curl handle, which is an object from PHP 8.0 on.
     */
    private static function _ssh(array $node, $seconds)
    {
        $curl = curl_init(
            sprintf('http://%s:%d/', self::urlHost($node['address']), (int)$node['sshPort'])
        );
        curl_setopt_array($curl, self::_common($seconds) + [CURLOPT_CONNECT_ONLY => true]);

        return $curl;
    }
}
