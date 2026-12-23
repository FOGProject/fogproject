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
 * Before PHP 8.3, curl cannot leave a name lookup that is still running: to
 * remove its handle waits for the resolver. So ask() keeps the handles, and PHP
 * frees them at the end of the request, after the answers are used and kept.
 * PHP-FPM sends the reply before that wait. Another server (php-cgi, php -S)
 * cannot, so there the client waits for the resolver too.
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
     * The part of the deadline after which SSH is tried as well.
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
     * Options for a test: CURLOPT_CONNECT_TO maps the port of a node to a
     * local one, and CURLOPT_QUICK_EXIT 0 acts as an old PHP. No other option
     * is read, so none can turn on a redirect or a proxy.
     *
     * @var array
     */
    private static $_testOptions = [];
    /**
     * The curl handles that PHP frees at the end of the request.
     *
     * @var array
     */
    private static $_held = [];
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
        $start = hrtime(true) / 1e9;
        $sshAfter = $start + $seconds * self::HTTP_SHARE;
        $deadline = $start + $seconds;
        $answers = array_fill_keys(array_keys($nodes), ['up' => false, 'free' => null]);
        $bodies = [];
        // [curl, node ID, is it SSH, is it done]. None is removed before the
        // answers are fixed, because a removal can wait for the resolver.
        $requests = [];
        // Node ID => the node, while SSH is not tried.
        $noSsh = [];
        $multi = curl_multi_init();
        foreach ($nodes as $id => $node) {
            // A signature reads the key of the node, which is one query.
            if (!self::_isHost($node['address']) || hrtime(true) / 1e9 >= $deadline) {
                continue;
            }
            $noSsh[$id] = $node;
            if (!$node['external']) {
                $curl = self::_http($node, $bodies, $id);
                curl_multi_add_handle($multi, $curl);
                $requests[] = [$curl, $id, false, false];
            }
        }
        do {
            // SSH: at once for an external node, else when HTTP failed or
            // had its share of the time. HTTP goes on beside it.
            foreach ($noSsh as $id => $node) {
                if ($node['external'] || hrtime(true) / 1e9 >= $sshAfter) {
                    unset($noSsh[$id]);
                    $curl = self::_ssh($node);
                    curl_multi_add_handle($multi, $curl);
                    $requests[] = [$curl, $id, true, false];
                }
            }
            curl_multi_exec($multi, $running);
            while ($done = curl_multi_info_read($multi)) {
                foreach ($requests as $key => list($curl, $id, $isSsh)) {
                    if ($curl !== $done['handle']) {
                        continue;
                    }
                    $requests[$key][3] = true;
                    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                    if ($isSsh) {
                        $answers[$id]['up'] = $answers[$id]['up'] || CURLE_OK === $done['result'];
                    } elseif ($status > 0) {
                        $answers[$id]['up'] = true;
                        unset($noSsh[$id]);
                        if (200 === $status && CURLE_OK === $done['result']) {
                            $answers[$id]['free'] = self::freeBytes((string)$bodies[$id]);
                        }
                    } elseif (isset($noSsh[$id])) {
                        // A node with only SSH is up too.
                        $noSsh[$id]['external'] = true;
                    }
                    break;
                }
            }
            $left = $deadline - hrtime(true) / 1e9;
            $open = count(array_filter($requests, static function ($request) {
                return !$request[3];
            })) + count($noSsh);
            if ($open > 0 && $left > 0 && -1 === curl_multi_select($multi, min(0.05, $left))) {
                usleep(1000);
            }
        } while ($open > 0 && $left > 0);
        foreach ($requests as list($curl, $id, $isSsh, $isDone)) {
            // A status that came is an HTTP answer, even with half a body.
            if (!$isDone && !$isSsh && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) > 0) {
                $answers[$id]['up'] = true;
            }
        }
        if (!self::_canLeave()) {
            self::_hold([$multi, $requests]);

            return $answers;
        }
        foreach ($requests as list($curl)) {
            curl_multi_remove_handle($multi, $curl);
        }
        curl_multi_close($multi);

        return $answers;
    }
    /**
     * Can curl leave a name lookup that is still running?
     *
     * @return bool
     */
    private static function _canLeave()
    {
        return defined('CURLOPT_QUICK_EXIT')
            && 0 !== (self::$_testOptions[constant('CURLOPT_QUICK_EXIT')] ?? 1);
    }
    /**
     * Keeps curl handles until the end of the request, and lets PHP-FPM send
     * the reply before PHP frees them.
     *
     * @param array $handles The handles.
     *
     * @return void
     */
    private static function _hold(array $handles)
    {
        if ([] === self::$_held) {
            register_shutdown_function(static function () {
                // A function that is registered now runs after all others, so
                // HttpMetrics has counted and the output is complete.
                register_shutdown_function(static function () {
                    if (function_exists('fastcgi_finish_request')) {
                        fastcgi_finish_request();
                    }
                });
            });
        }
        self::$_held[] = $handles;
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
     * Is the address an IP address or a name, and nothing more?
     *
     * 'a@b', 'a/b' or 'a:80' in a URL would send the signature to another
     * host or port. A name may have an underscore: the resolver takes it.
     *
     * @param string $address The address of a node.
     *
     * @return bool
     */
    private static function _isHost($address)
    {
        $plain = preg_replace('/^\[(.*)\]$/D', '$1', $address);

        return false !== filter_var($plain, FILTER_VALIDATE_IP)
            || 1 === preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/D', $address);
    }
    /**
     * The options both requests share.
     *
     * There is no time limit here: before PHP 8.3 a request that curl ends for
     * its time waits for the resolver. ask() keeps the deadline.
     *
     * @return array
     */
    private static function _common()
    {
        // PHP 8.3: do not wait for a slow name lookup when the handle closes.
        $quick = defined('CURLOPT_QUICK_EXIT') ? [constant('CURLOPT_QUICK_EXIT') => 1] : [];

        return [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // '' turns off a proxy from the environment as well.
            CURLOPT_PROXY => '',
            CURLOPT_NOSIGNAL => true
        ] + array_intersect_key(self::$_testOptions, [CURLOPT_CONNECT_TO => true] + $quick) + $quick;
    }
    /**
     * A signed request for the free space of a node, at the path that the
     * dashboard asks.
     *
     * @param array      $node   The node.
     * @param array      $bodies Node ID => the body, filled as it arrives.
     * @param int|string $id     The node ID.
     *
     * @return resource A curl handle, which is an object from PHP 8.0 on.
     */
    private static function _http(array $node, array &$bodies, $id)
    {
        $bodies[$id] = '';
        $url = sprintf(
            '%s://%s/fog/status/freespace.php?path=%s',
            self::$httpproto,
            self::urlHost($node['address']),
            // Encoded: a '+' in base64 reads as a space in a query.
            rawurlencode(base64_encode((string)$node['path']))
        );
        $curl = curl_init($url);
        curl_setopt_array(
            $curl,
            self::_common() + FOGURLRequests::NODE_TLS_OPTIONS + [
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
     * @param array $node The node.
     *
     * @return resource A curl handle, which is an object from PHP 8.0 on.
     */
    private static function _ssh(array $node)
    {
        $curl = curl_init(
            sprintf('http://%s:%d/', self::urlHost($node['address']), (int)$node['sshPort'])
        );
        curl_setopt_array($curl, self::_common() + [CURLOPT_CONNECT_ONLY => true]);

        return $curl;
    }
}
