<?php
/**
 * The taskless Waiting Room heartbeat.
 *
 * PHP version 7.4+
 */
use FOG\Base\FOGBase;
use FOG\TaskHandling\WaitingRoom;

define('FOG_MACHINE_REQUEST', true);
require '../commons/base.inc.php';

header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');
if ((string)filter_input(INPUT_SERVER, 'REQUEST_METHOD') !== 'POST') {
    http_response_code(405);
    exit;
}
try {
    echo WaitingRoom::poll(
        (string)filter_input(INPUT_POST, 'token'),
        strtolower((string)filter_input(INPUT_POST, 'mac')),
        (int)filter_input(INPUT_POST, 'sequence', FILTER_VALIDATE_INT)
    );
} catch (\Throwable $error) {
    FOGBase::logFaultOnce('Could not update Waiting Room presence: ' . FOGBase::shortName($error));
    http_response_code(503);
}
