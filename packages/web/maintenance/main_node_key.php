<?php
/**
 * Makes the main server's own node key, and trusts it for its own record.
 *
 * PHP version 7.4+
 *
 * @category Main_Node_Key
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Net\NodeIdentity;
use FOG\Net\NodeSshHostKeys;
use FOG\Router\Route;
use FOG\Service\FOGService;

/**
 * Makes the main server's own node key, and trusts it for its own record
 * (#3128, ADR 0063 D15).
 *
 * The replicator signs the file check of a copied image with the node key of
 * this machine. A storage node enrolls its key through service/nodecert.php.
 * The main server holds the database, so the installer runs this as root. The
 * key stays root-only here: no web request signs with it. The installer runs it
 * from the copy of the code that only root can change (#3930, ADR 0069).
 *
 *   php main_node_key.php --ip=<address of this server>
 *
 * Only the node records at an address of this machine get the key, and only
 * when it holds the given address. The record can hold the address of another
 * network card (#4065). A different key that is already trusted stays,
 * and the new one waits for an admin (NodeIdentity::enroll()).
 *
 * With a trusted key it also stores the SSH host keys of this machine, which a
 * storage node reports in node_creds.php (#3995, NodeSshHostKeys).
 *
 * Exit status: 0 done, or nothing to do (a storage node), 1 refused or failed,
 * 2 bad usage. One line on stdout says what happened, and it never holds a
 * key. Over a web SAPI it answers 404.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
// A machine entry point, as a daemon is.
define('FOG_MACHINE_REQUEST', true);
register_shutdown_function(function () {
    if (!defined('FOG_MAINTENANCE_BOOTED')) {
        echo 'failed: FOG stopped while starting (database schema not'
            . ' current, or database unreachable); see the error log';
        exit(1);
    }
});
require __DIR__ . '/../commons/base.inc.php';
define('FOG_MAINTENANCE_BOOTED', true);

if (2 !== count($argv) || 0 !== strpos($argv[1], '--ip=')) {
    fwrite(STDERR, "usage: main_node_key.php --ip=<address>\n");
    exit(2);
}
if (FOGService::onStorageNodeInstall()) {
    // A storage node enrolls its key through the main server.
    exit(0);
}

/**
 * Is an address on an interface of this machine? Read from the interface list,
 * not by a bind, which succeeds for any address when net.ipv4.ip_nonlocal_bind
 * is 1 (see holdsAddress() in create_update_node.php).
 *
 * @param string $ip A valid IP address.
 *
 * @return bool
 */
function onThisMachine($ip)
{
    // Fails closed where disable_functions removes it.
    $interfaces = function_exists('net_get_interfaces') ? net_get_interfaces() : false;
    foreach ((array)$interfaces as $interface) {
        foreach ((array)($interface['unicast'] ?? []) as $entry) {
            // An IPv6 link-local address carries a zone, as fe80::1%eth0.
            $address = explode('%', (string)($entry['address'] ?? ''))[0];
            if (filter_var($address, FILTER_VALIDATE_IP) && inet_pton($address) === inet_pton($ip)) {
                return true;
            }
        }
    }
    return false;
}

$ip = substr($argv[1], strlen('--ip='));
if (!filter_var($ip, FILTER_VALIDATE_IP)) {
    echo 'refused: the address is not an IP address';
    exit(1);
}
if (!onThisMachine($ip)) {
    echo "refused: $ip is not an address this machine holds";
    exit(1);
}
try {
    // Every record of this machine: one machine, one key, as nodecert.php does.
    $nodeIDs = Route::getIds('storagenode', FOGService::installerNodeFilter($ip));
    if (count($nodeIDs) < 1) {
        echo "failed: no storage node is registered at $ip or at another address of this server";
        exit(1);
    }
    $pem = NodeIdentity::ensureKey();
    $file = NodeIdentity::keyFile();
    // A key that a storage node install left is readable by the web server.
    if (null === $pem || !chmod($file, 0600) || !chmod(dirname($file), 0700)) {
        echo 'failed: the node key could not be made root-only';
        exit(1);
    }
    $state = NodeIdentity::enroll($nodeIDs, $pem);
} catch (\Exception $e) {
    error_log('FOG main node key: ' . $e->getMessage());
    echo 'failed: the node key was not stored; see the error log';
    exit(1);
}
if ('approved' === $state) {
    echo 'The node key of this server is trusted.';
    try {
        $hostKeys = NodeSshHostKeys::ofThisMachine();
        if (count($hostKeys) < 1) {
            $why = 'were not found';
        } elseif (!NodeSshHostKeys::store(array_map('intval', $nodeIDs), NodeIdentity::fingerprint($pem), $hostKeys)) {
            $why = 'were not stored';
        }
    } catch (\Exception $e) {
        error_log('FOG main node key: ' . $e->getMessage());
        $why = 'were not stored (see the error log)';
    }
    if (isset($why)) {
        echo " Its SSH host keys $why, so FOG cannot read the state of its storage folders.";
    }
    exit(0);
}
if ('pending' === $state) {
    // Another record of this machine can trust the key already. store() writes
    // only the records that do.
    try {
        NodeSshHostKeys::store(array_map('intval', $nodeIDs), NodeIdentity::fingerprint($pem), NodeSshHostKeys::ofThisMachine());
    } catch (\Exception $e) {
        error_log('FOG main node key: ' . $e->getMessage());
    }
    echo 'The node key of this server is new. An admin must approve it on the storage node page.';
    exit(0);
}
echo 'failed: the node key is not usable';
exit(1);
