<?php
/**
 * FOS reads the scripts it runs as root from the FOG server over HTTPS
 * (plain HTTP on an HTTP netboot).
 *
 * PHP version 7.4+
 *
 * @category FosScripts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Net\FosScriptsEndpoint;

/**
 * FOS reads the post-init and post-download scripts of its storage group.
 *
 * GET ?op=scripts&tree=T&group=G answers the listing JSON. GET
 * ?op=script&tree=T&group=G&path=P answers the file. The scripts live in the
 * script store on the FOG server, never on a share. The endpoint takes no
 * credential: a taskless boot has no task to hold a token, and FOS checks
 * the size and sha256 of each file against the listing over TLS (on an
 * HTTP netboot, over the network that boot already trusts).
 *
 * Thin on purpose: FosScriptsEndpoint::handle() decides everything, so a
 * test drives every status code without a web server.
 *
 * @category FosScripts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is FOS, which holds no user. Declared per
 * file -- see Authorization::_hasNoPrincipal().
 */
define('FOG_MACHINE_REQUEST', true);

try {
    require '../commons/base.inc.php';
    $answer = FosScriptsEndpoint::handle(
        [
            'op' => filter_input(INPUT_GET, 'op'),
            'tree' => filter_input(INPUT_GET, 'tree'),
            'group' => filter_input(INPUT_GET, 'group'),
            'owner' => filter_input(INPUT_GET, 'owner'),
            'path' => filter_input(INPUT_GET, 'path'),
        ]
    );
} catch (\Throwable $e) {
    $line = 'FOG: fosscripts request failed: ' . $e->getMessage();
    if (class_exists(FOGBase::class, false)) {
        FOGBase::logFault($line);
    } else {
        error_log($line);
    }
    $answer = [
        'status' => 500,
        'type' => 'text/plain',
        'body' => 'server error',
    ];
}

// base.inc.php buffers the output through Initiator::sanitizeOutput(),
// which collapses whitespace. A script must reach FOS byte for byte (FOS
// checks its sha256 against the listing), so every buffer is closed before
// the answer.
while (ob_get_level() > 0) {
    ob_end_clean();
}
http_response_code($answer['status']);
header('Content-Type: ' . $answer['type']);
echo $answer['body'];
