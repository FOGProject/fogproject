<?php
/**
 * One isolated scheduled Remote FOG Apply cycle.
 *
 * @category RemoteApply
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../etc/config.php';
require __DIR__ . '/../lib/service_lib.php';

use FOG\Service\FOGService;
use FOG\Service\RemoteApplySchedule;

try {
    if (FOGService::isMainServer() && (int)FOGService::getSetting('SYNCREPLICATORGLOBALENABLED') > 0) {
        RemoteApplySchedule::runDue(null, static function (string $line): void {
            Service_Log_message(FOG_LOG_DIR . DS . 'fogsyncreplicator.log', 'RemoteApply', $line);
        });
    }
} catch (\Throwable $error) {
    Service_Log_message(FOG_LOG_DIR . DS . 'fogsyncreplicator.log', 'RemoteApply', _('The scheduled Remote FOG Apply worker stopped.'));
    exit(1);
}
