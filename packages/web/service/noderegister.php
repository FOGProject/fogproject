<?php
/**
 * Registers a storage node, and changes its credentials and its address.
 *
 * PHP version 7.4+
 *
 * @category NodeRegister
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Net\NodeRegisterEndpoint;

/**
 * A storage node has no right to write its own record (#2987, ADR 0061). The
 * installer of a node posts what it wants, as JSON, to this endpoint:
 * newNode and nodePass carry an HMAC keyed with the storage password
 * (X-FOG-Node-Time, X-FOG-Node-Nonce, X-FOG-Node-Mac). nodeIp is signed with
 * the report key the node enrolled through service/nodecert.php
 * (X-FOG-Node-Key, -Time, -Nonce, -Sig). FOG\Net\NodeRegisterEndpoint checks
 * the proof, the time, the nonce and the source address, then writes only
 * what the command allows.
 *
 * This is a service endpoint, not a REST route: it has no OpenAPI entry.
 *
 * @category NodeRegister
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a storage node, which holds no user
 * credential. See Authorization::_hasNoPrincipal().
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';

header('Content-Type: application/json');

$headers = [];
foreach (['key', 'time', 'nonce', 'sig', 'mac'] as $name) {
    $headers['x-fog-node-' . $name] = (string)filter_input(
        INPUT_SERVER,
        'HTTP_X_FOG_NODE_' . strtoupper($name)
    );
}
$path = (string)parse_url((string)filter_input(INPUT_SERVER, 'REQUEST_URI'), PHP_URL_PATH);
// The cap is read before the body is, so an oversized body is not buffered.
$length = (int)filter_input(INPUT_SERVER, 'CONTENT_LENGTH');
if ($length > NodeRegisterEndpoint::MAX_BODY) {
    // One line like the other refusals (NodeRegisterEndpoint::handle()).
    error_log(
        sprintf(
            'FOG noderegister: a request from %s refused (413): too large',
            addcslashes((string)filter_input(INPUT_SERVER, 'REMOTE_ADDR'), "\0..\37\177")
        )
    );
    http_response_code(413);
    echo json_encode(['error' => 'too large']);
    exit;
}
$body = (string)file_get_contents('php://input', false, null, 0, NodeRegisterEndpoint::MAX_BODY + 1);

list($code, $payload) = NodeRegisterEndpoint::handle(
    $headers,
    (string)filter_input(INPUT_SERVER, 'REQUEST_METHOD'),
    $path,
    $body,
    time(),
    (string)filter_input(INPUT_SERVER, 'REMOTE_ADDR')
);
http_response_code($code);
echo json_encode($payload);
