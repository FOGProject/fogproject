<?php
/**
 * FOS gets the secrets of its post-init and post-download scripts here.
 *
 * PHP version 7.4+
 *
 * @category FosSecrets
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Net\FosSecretsEndpoint;

/**
 * POST mac, plus fogreporttoken or fogtoken, answers NAME=BASE64 lines.
 *
 * The wire format and every rule are in the header of
 * FosSecretsEndpoint. In short: a value goes only to a boot that posts its
 * task's token in the POST body, and only when FOG_HOSTKEY_ALLOWED_SOURCES is
 * set and the caller is inside it. Every refusal answers 200 with no body.
 * A token or a MAC in the query string is never read.
 *
 * Thin on purpose: FosSecretsEndpoint::handle() decides everything, so a
 * test drives every answer without a web server.
 *
 * @category FosSecrets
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
    $answer = FosSecretsEndpoint::handle(
        [
            'mac' => filter_input(INPUT_POST, 'mac'),
            'reporttoken' => filter_input(INPUT_POST, 'fogreporttoken'),
            'boottoken' => filter_input(INPUT_POST, 'fogtoken'),
            // filter_input(INPUT_SERVER) answers null under some SAPIs
            // (php-cgi, some FastCGI setups), and a null caller is denied
            // when a policy is set. $_SERVER holds the same SAPI value.
            'remote' => filter_input(INPUT_SERVER, 'REMOTE_ADDR')
                ?: ($_SERVER['REMOTE_ADDR'] ?? ''),
        ]
    );
} catch (\Throwable $e) {
    $line = 'FOG: fossecrets request failed: ' . $e->getMessage();
    if (class_exists(FOGBase::class, false)) {
        FOGBase::logFault($line);
    } else {
        error_log($line);
    }
    $answer = [
        'status' => 500,
        'type' => 'text/plain',
        'body' => '',
    ];
}

http_response_code($answer['status']);
header('Content-Type: ' . $answer['type']);
// The body holds secrets: no proxy or browser keeps it.
header('Cache-Control: no-store');
echo $answer['body'];
