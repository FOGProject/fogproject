<?php
/**
 * One pass over the marked shares of this machine (#3818, ADR 0068).
 *
 * FOGScheduler starts it as root, on the main server and on each storage
 * node: nodeshares.php <service start> <log file>.
 *
 * @category NodeShares
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}
require __DIR__ . '/../etc/config.php';
require __DIR__ . '/../lib/service_lib.php';

use FOG\Service\FOGService;
use FOG\Service\NodeShareWorker;

FOGService::$log = $argv[2];
(new NodeShareWorker())->run($argv[1]);
