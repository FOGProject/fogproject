<?php

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Net\ReportToken;
use FOG\Util\BiosProfileTask;

define('FOG_MACHINE_REQUEST', true);
require '../commons/base.inc.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new \RuntimeException(_('Use POST for a BIOS profile task.'), 405);
    }
    $task = filter_input(INPUT_POST, 'taskid', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $mode = filter_input(INPUT_POST, 'operation');
    $revision = null;
    $observation = null;
    if ($mode === 'result') {
        $revision = filter_input(INPUT_POST, 'revision', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $observation = filter_input(INPUT_POST, 'observation');
        if (!is_int($revision) || !is_string($observation) || $observation === '') {
            throw new \InvalidArgumentException(_('A revision and observation are required.'), 400);
        }
    }
    if (!$task || !in_array($mode, ['start', 'result'], true)) {
        throw new \InvalidArgumentException(_('A task identifier and operation are required.'), 400);
    }
    FOGBase::getHostItem(false);
    $host = FOGBase::$Host;
    if (!$host instanceof Host) {
        throw new \RuntimeException(_('BIOS profile task not authorized.'), 403);
    }
    $shutdown = null;
    $result = BiosProfileTask::exchange(
        $host,
        $task,
        ReportToken::posted(),
        (string)FOGBase::$remoteaddr,
        $revision,
        $observation,
        $shutdown
    );
    if ($shutdown !== null) {
        header('X-FOG-Shutdown: ' . (int)$shutdown);
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $status = (int)$e->getCode();
    if (!in_array($status, [400, 403, 405, 409, 413, 422], true)) {
        $status = 500;
    }
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['error' => $status === 500 ? _('Could not process the BIOS profile task.') : $e->getMessage()]);
}
