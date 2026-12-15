<?php
/**
 * A storage node stub and the firmware cache URL builder, for the tests of
 * the firmware node offer (#2874, slice 5c).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only. tests/firmware-cache-node-offer.test.php and the render harness
 * (tests/lib/bootmenu-render.php) both use them, so the two cannot drift.
 * The URL builder follows the contract of ContentToken::serviceUrl() with
 * the scheme https and the path service/firmware-cache.php, and needs no
 * helper of the node cache slice.
 */

/**
 * A node with the fields the offer reads. A field not given has a default
 * that makes the node eligible.
 *
 * @param array $fields the fields that replace the defaults
 *
 * @return object
 */
function fwNodeStub(array $fields = [])
{
    return new class($fields + [
        'ip' => '10.0.0.5',
        'isEnabled' => '1',
        'serveHttps' => '1',
        'tlsPin' => 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=',
        'webroot' => '/fog',
    ]) {
        private $_f;

        /**
         * @param array $f the node fields
         */
        public function __construct(array $f)
        {
            $this->_f = $f;
        }

        /**
         * @param string $key the field name
         *
         * @return mixed the field value, or '' when it is not set
         */
        public function get($key = '')
        {
            return $this->_f[$key] ?? '';
        }
    };
}

/**
 * The firmware cache URL of a node. An IPv6 address is in brackets, as
 * FOGBase::urlHost does it; an empty web root is fog. Nothing else is
 * cleaned, so a test can feed a bad web root and see the offer refuse it.
 *
 * @param string $ip      the node address
 * @param string $webroot the node web root
 *
 * @return string
 */
function fwNodeUrl(string $ip, string $webroot)
{
    $webroot = trim($webroot, '/');
    $ip = trim($ip);
    $host = false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
        ? "[$ip]" : $ip;
    return "https://$host/" . ('' === $webroot ? 'fog' : $webroot)
        . '/service/firmware-cache.php';
}
