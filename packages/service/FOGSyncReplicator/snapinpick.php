<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../etc/config.php';
require __DIR__ . '/../lib/service_lib.php';

use FOG\Service\FOGService;
use FOG\Service\RemoteSnapinPick;

try {
    if (FOGService::isMainServer() && (int)FOGService::getSetting('SYNCREPLICATORGLOBALENABLED') > 0) {
        RemoteSnapinPick::runOne();
    }
} catch (\Throwable $error) {
    // class-name consumer: the logs contain the error type only.
    $type = get_class($error);
    Service_Log_message(
        FOG_LOG_DIR . DS . 'fogsyncreplicator.log',
        'SnapinPick',
        sprintf(_('The remote snapin worker stopped (%s).'), strpos($type, '@') === false ? $type : 'anonymous exception')
    );
    exit(1);
}
