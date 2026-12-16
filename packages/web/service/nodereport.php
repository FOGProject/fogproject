<?php
/**
 * Takes the archive and restore results of a storage node.
 *
 * PHP version 7.4+
 *
 * @category NodeReport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Net\NodeReportEndpoint;

/**
 * A storage node has no right to write the archive and restore rows (#2974,
 * ADR 0059). It posts what it did, as JSON, signed with the key it enrolled
 * through service/nodecert.php (type=identity): the headers X-FOG-Node-Key
 * (the key's fingerprint), X-FOG-Node-Time, X-FOG-Node-Nonce and
 * X-FOG-Node-Sig. FOG\Net\NodeReportEndpoint checks the signature, the time,
 * the nonce, and then each operation against the rows of this server.
 *
 * This is a service endpoint, not a REST route: it has no OpenAPI entry.
 *
 * @category NodeReport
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
foreach (['key', 'time', 'nonce', 'sig'] as $name) {
    $headers['x-fog-node-' . $name] = (string)filter_input(
        INPUT_SERVER,
        'HTTP_X_FOG_NODE_' . strtoupper($name)
    );
}
$path = (string)parse_url((string)filter_input(INPUT_SERVER, 'REQUEST_URI'), PHP_URL_PATH);
// The cap is read before the body is, so an oversized body is not buffered.
$length = (int)filter_input(INPUT_SERVER, 'CONTENT_LENGTH');
if ($length > NodeReportEndpoint::MAX_BODY) {
    http_response_code(413);
    echo json_encode(['error' => 'too large']);
    exit;
}
$body = (string)file_get_contents('php://input', false, null, 0, NodeReportEndpoint::MAX_BODY + 1);

list($code, $payload) = NodeReportEndpoint::handle(
    $headers,
    (string)filter_input(INPUT_SERVER, 'REQUEST_METHOD'),
    $path,
    $body,
    time()
);
http_response_code($code);
echo json_encode($payload);
