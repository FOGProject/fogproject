<?php
/**
 * FOS reads the manifest and the files of its task's image over HTTPS.
 *
 * PHP version 7.4+
 *
 * @category Content
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Net\ContentEndpoint;
use FOG\Router\Route;

/**
 * FOS reads the manifest and the files of its task's image (ADR 0046).
 *
 * GET ?op=manifest&imageid=N answers the manifest JSON. GET
 * ?op=file&imageid=N&path=P answers the file: PHP checks the caller and the
 * path, then the web server sends the bytes (ContentSender). The credential is
 * the header `Authorization: Bearer <token>`, the token that hostinfo.php sent
 * in fogcontenttoken. A query string would put it in the access log.
 *
 * A capture uploads over the same entry point (#3028): PUT ?op=put&path=P
 * &offset=O appends a piece, POST ?op=reset clears the staging folder, and
 * POST ?op=commit&path=P&size=S&sha256=H names the file once its size and
 * SHA-256 match. The credential is the upload token that hostinfo.php sent
 * in fogcontentuptoken, and it alone names the task.
 *
 * Thin on purpose: ContentEndpoint::handle() decides everything, so a test
 * drives every status code without a web server.
 *
 * @category Content
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is FOS, which holds no user. Its
 * credential is the per-task read token that ContentEndpoint checks. Declared
 * per file -- see Authorization::_hasNoPrincipal().
 */
define('FOG_MACHINE_REQUEST', true);

try {
    require '../commons/base.inc.php';
    // For the main server: what this node can do with a storage pool.
    header('X-FOG-Capture-Pool: 1');
    header('X-FOG-Archive-Pool: 1');
    // A storage node that pulls an image of its group sends no Bearer token,
    // but nodeid and the X-FOG-Node-* headers (ADR 0046, step 2). handle()
    // reads no server variable itself.
    $answer = ContentEndpoint::handle(
        Route::bearerCredential(),
        [
            'op' => filter_input(INPUT_GET, 'op'),
            'imageid' => filter_input(INPUT_GET, 'imageid'),
            'nodeid' => filter_input(INPUT_GET, 'nodeid'),
            'path' => filter_input(INPUT_GET, 'path'),
            'kind' => filter_input(INPUT_GET, 'kind'),
            'task' => filter_input(INPUT_GET, 'task'),
            'offset' => filter_input(INPUT_GET, 'offset'),
            'size' => filter_input(INPUT_GET, 'size'),
            'sha256' => filter_input(INPUT_GET, 'sha256'),
        ],
        // A capture upload (#3028) needs the method and the Content-Length
        // text. The body reader is the default of ContentEndpoint.
        [
            'method' => function (): string {
                return (string)filter_input(INPUT_SERVER, 'REQUEST_METHOD');
            },
            'length' => function (): string {
                return (string)filter_input(INPUT_SERVER, 'CONTENT_LENGTH');
            },
        ],
        [
            'id' => filter_input(INPUT_SERVER, 'HTTP_X_FOG_NODE_ID'),
            'time' => filter_input(INPUT_SERVER, 'HTTP_X_FOG_NODE_TIME'),
            'mac' => filter_input(INPUT_SERVER, 'HTTP_X_FOG_NODE_MAC'),
            'sig' => filter_input(INPUT_SERVER, 'HTTP_X_FOG_NODE_SIG'),
            'addr' => filter_input(INPUT_SERVER, 'REMOTE_ADDR'),
        ]
    );
} catch (\Throwable $e) {
    $line = 'FOG: content request failed: ' . $e->getMessage();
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

// A snapin download streams its own bytes, so its headers are already sent.
if (!headers_sent()) {
    http_response_code($answer['status']);
    if (401 === $answer['status']) {
        header('WWW-Authenticate: Bearer');
    }
    if (isset($answer['retryAfter'])) {
        header('Retry-After: ' . (int)$answer['retryAfter']);
    }
}
// A file answer has no body: ContentSender sent its own headers, and the
// web server substitutes the file.
if ('' !== $answer['type']) {
    header('Content-Type: ' . $answer['type']);
    echo $answer['body'];
}
