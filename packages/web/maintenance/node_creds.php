<?php
/**
 * Fetches the credentials of a storage node from the main server.
 *
 * PHP version 7.4+
 *
 * @category Node_Creds
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Net\NodeSshHostKeys;
use FOG\Service\FOGService;
use FOG\Service\NodeCredsCache;
use FOG\Service\NodeReportClient;

/**
 * Fetches the credentials of a storage node from the main server (#2998).
 *
 * The installer runs this as root right after it enrolls the report key of the
 * node (packages/pki/node-cert-request.sh, _fetchNodeCreds). Without it a new
 * node holds no key of its own until a daemon makes its first pass, and the
 * main server's signed calls to the node (getfiles, freespace, hw) fail until
 * then. The key is root-only, so this runs as root, as a daemon does. The file
 * it writes is readable by the web server (NodeCredsCache::write()).
 *
 * It also reports the SSH host keys of this node, signed with the report key
 * (#3995, NodeSshHostKeys). The main server signs in to no other machine to
 * read the state of the storage folders.
 *
 *   php node_creds.php
 *
 * Exit status: 0 done, or nothing to do (the main server), 1 the main server
 * did not answer with the credentials (the reason is one line on stdout; the
 * first daemon pass tries again), 2 bad usage. With the credentials here, but
 * no host keys on the main server: 3 the report failed, 4 this node has no
 * readable host key, 5 the main server does not know this report yet. Over a
 * web SAPI it answers 404.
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

if (count($argv) > 1) {
    fwrite(STDERR, "usage: node_creds.php\n");
    exit(2);
}
if (!FOGService::onStorageNodeInstall()) {
    // The main server holds every secret itself.
    exit(0);
}
$state = NodeCredsCache::refresh(new NodeReportClient([]), time());
if ('ok' !== $state) {
    echo 'the main server did not answer with the node credentials (' . $state . ')';
    exit(1);
}
$hostKeys = NodeSshHostKeys::ofThisMachine();
if (count($hostKeys) < 1) {
    echo 'this node has no readable SSH host keys';
    exit(4);
}
$answer = (new NodeReportClient([]))->send([['op' => 'sshHostKeys', 'keys' => $hostKeys]]);
if (empty($answer[0]['ok'])) {
    echo 'the SSH host keys of this node were not stored on the main server';
    exit('unknown operation' === ($answer[0]['error'] ?? '') ? 5 : 3);
}
exit(0);
