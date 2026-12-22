<?php
/**
 * Check if the node exists and return it
 *
 * Command line only (GH-2529). The installer runs this as the web user:
 *
 *   php check_node_exists.php --ip=<address>
 *
 * Prints "exists" when a storage node is registered at the address, and
 * nothing when none is. Exit status: 0 for either answer, 2 for a missing or
 * invalid address, 1 when the lookup itself fails. Over a web SAPI it answers
 * 404 and does nothing else.
 *
 * PHP version 7.4+
 *
 * @category Check_Node_Exists
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Db\DatabaseManager;
use FOG\Managers\StorageNodeManager;

/**
 * Check if the node exists and return it
 *
 * PHP version 7.4+
 *
 * @category Check_Node_Exists
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
// GH-2529: this was a web endpoint behind a same-machine check on
// REMOTE_ADDR. Any local user, or a reverse proxy on the same box, passed that
// check. It now refuses everything but the command line, and the web server
// denies the whole maintenance/ directory as well. This runs before anything
// is loaded, so a web request does no work.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// The boot can end the process by itself. On a database schema that is not
// current it redirects and exits, which is a 308 on the web and a silent
// "exit 0" here. So a run that never got past the boot says so and exits 1.
register_shutdown_function(function () {
    if (!defined('FOG_MAINTENANCE_BOOTED')) {
        echo 'failed: FOG stopped while starting (database schema not'
            . ' current, or database unreachable); see the error log';
        exit(1);
    }
});
require __DIR__ . '/../commons/base.inc.php';
define('FOG_MAINTENANCE_BOOTED', true);

$ip = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--ip=(.*)$/s', $arg, $m)) {
        $ip = trim($m[1]);
        continue;
    }
    fwrite(STDERR, "usage: check_node_exists.php --ip=<address>\n");
    exit(2);
}
if (null === $ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
    fwrite(STDERR, "usage: check_node_exists.php --ip=<address>\n");
    exit(2);
}

$val = '';
$exists = (new StorageNodeManager())
    ->exists($ip, '', 'ip');
if ($exists) {
    $val = 'exists';
} elseif (DatabaseManager::getDB()->error) {
    // exists() answers false for a query that failed too. The installer skips
    // a node move on "none", so a failed query must not read as one (#3353).
    echo 'failed: the storage node lookup did not run; see the error log';
    exit(1);
}
echo $val;
exit(0);
