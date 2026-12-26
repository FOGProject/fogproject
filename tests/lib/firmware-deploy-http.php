<?php
/** Test-only HTTP adapter for the native firmware and deployment handlers. */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\StorageNode;
use FOG\TaskHandling\TaskQueue;
use FOG\TaskHandling\TaskingElement;

require_once __DIR__ . '/edit-field-db.php';

FogTestHarness::boot('firmware-deploy-http');
$db = (string)getenv('FOG_TEST_FIRMWARE_DB');
efdBind(efdConnect($db), $db);
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ('/service/firmware.php' === $path) {
    $source = (string)file_get_contents(dirname(__DIR__, 2) . '/packages/web/service/firmware.php');
    eval('?>' . str_replace("require '../commons/base.inc.php';", '', $source));
    return;
}
if (!in_array($path, ['/service/mc_checkin.php', '/service/Pre_Stage1.php'], true)) {
    http_response_code(404);
    return;
}
FOGCore::getHostItem(false, false, true, false, false, (string)filter_input(INPUT_POST, 'mac'));
$task = FOGBase::$Host->get('task');
if (!$task || !$task->isValid()) {
    http_response_code(404);
    return;
}
$queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
foreach ([
    'Task' => $task, 'imagingTask' => true, 'Image' => $task->getImage(), 'StorageNode' => new StorageNode(1),
] as $property => $value) {
    $field = new \ReflectionProperty(TaskingElement::class, $property);
    if (PHP_VERSION_ID < 80100) {
        $field->setAccessible(true);
    }
    $field->setValue($queue, $value);
}
$queue->checkIn();
