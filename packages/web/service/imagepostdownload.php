<?php

use FOG\Base\FOGCore;
use FOG\Items\Task;
use FOG\Net\FosTaskToken;
use FOG\Util\ImagePostDownloadScripts;

define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if ('POST' !== filter_input(INPUT_SERVER, 'REQUEST_METHOD')) {
    http_response_code(405);
    header('Allow: POST');
    return;
}

try {
    $mac = (string)filter_input(INPUT_POST, 'mac');
    if ('' === $mac) {
        http_response_code(403);
        return;
    }
    FOGCore::getHostItem(false, false, true, false, false, $mac);
    $taskID = 0;
    $reason = FosTaskToken::refusal(
        FOGCore::$Host,
        (array)FOGCore::$postedMacs,
        (string)filter_input(INPUT_POST, 'fogreporttoken'),
        (string)filter_input(INPUT_POST, 'fogtoken'),
        [],
        $taskID
    );
    $asked = (int)filter_input(INPUT_POST, 'taskid');
    if ('' !== $reason || ($asked > 0 && $taskID !== $asked)) {
        http_response_code(403);
        return;
    }
    $task = new Task($taskID);
    $group = (int)$task->getStorageNode()->get('storagegroupID');
    $owner = null;
    $names = ImagePostDownloadScripts::names($task, $group, $owner);
    echo json_encode([
        'version' => 1,
        'group' => $group,
        'owner' => $owner,
        'names' => $names,
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    FOGCore::logFault('Image post-download plan: ' . $error->getMessage());
    http_response_code(503);
}
