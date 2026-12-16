<?php
/**
 * The one routing point of a storage node's database writes (#2988).
 *
 * PHP version 7.4+
 *
 * @category NodeWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

/**
 * A storage node writes nothing to the database (ADR 0062). Each write method
 * of a manager asks route() first:
 *
 *     if (!NodeWrites::route(['op' => 'verify', ...], $result)) {
 *         return ...;   // the main server took it, or it was dropped
 *     }
 *     ...                // the direct write, as ever
 *
 * route() answers true, "write directly", on the main server (no storage
 * node install), and on a storage node only when the main server answered 404:
 * that main server is older than this node and has no nodereport.php. The
 * fallback is for one release (#2988). Any other refusal, and no answer at
 * all, answer false: nothing is written, and the log gets one line an hour
 * for each operation.
 *
 * @category NodeWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeWrites
{
    /**
     * The client, when a test or an earlier call set one.
     *
     * @var NodeReportClient|null
     */
    private static $_client = null;
    /**
     * A test's answer to "is this a storage node install"; null asks FOGService.
     *
     * @var bool|null
     */
    private static $_node = null;

    /**
     * Sets the seams of a test. Call with no arguments to put them back.
     *
     * @param NodeReportClient|null $client The client.
     * @param bool|null             $node   Is this a storage node install?
     *
     * @return void
     */
    public static function useForTest(?NodeReportClient $client = null, ?bool $node = null): void
    {
        self::$_client = $client;
        self::$_node = $node;
    }

    /**
     * Is this machine a storage node install?
     *
     * @return bool
     */
    public static function active(): bool
    {
        return null !== self::$_node
            ? self::$_node
            : (bool)FOGService::onStorageNodeInstall();
    }

    /**
     * The client of this machine.
     *
     * @return NodeReportClient
     */
    private static function _client(): NodeReportClient
    {
        if (null === self::$_client) {
            // No ids: the main server acts for every record this key is
            // bound to.
            self::$_client = new NodeReportClient([]);
        }
        return self::$_client;
    }

    /**
     * Sends operations, as one request, from a storage node.
     *
     * @param array $ops     The operations.
     * @param array $results Set to one result per operation when the main
     *                       server answered.
     *
     * @return bool true when the caller writes directly
     */
    public static function routeMany(array $ops, &$results = null): bool
    {
        $results = null;
        if (!self::active()) {
            return true;
        }
        $client = self::_client();
        $answer = $client->send($ops);
        if (null === $answer) {
            // A 404: the main server is older than this node and has no
            // nodereport.php. Write directly, for one release (#2988).
            if (404 === $client->lastCode()) {
                return true;
            }
            $names = [];
            foreach ($ops as $op) {
                $names[(string)($op['op'] ?? '')] = true;
            }
            $client->note(
                sprintf(
                    _('The %s write was not made: the main server did not take it'),
                    implode(',', array_keys($names))
                )
            );
            return false;
        }
        $results = $answer;
        return false;
    }

    /**
     * Sends one operation from a storage node.
     *
     * @param array      $op     The operation.
     * @param array|null $result Set to the result when the main server answered.
     *
     * @return bool true when the caller writes directly
     */
    public static function route(array $op, &$result = null): bool
    {
        $result = null;
        $direct = self::routeMany([$op], $results);
        if (is_array($results) && isset($results[0]) && is_array($results[0])) {
            $result = $results[0];
        }
        return $direct;
    }

    /**
     * Did the main server accept a result?
     *
     * @param array|null $result The result of route().
     *
     * @return bool
     */
    public static function accepted($result): bool
    {
        return is_array($result) && !empty($result['ok']);
    }
}
