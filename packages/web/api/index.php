<?php
/**
 * Index/handler for api subsystem.
 *
 * PHP version 7.4+
 *
 * @category APIHandler
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

use FOG\Router\Route;

// What PHP said while it read the request, before any code can replace it:
// UploadLimit::filesDropped() reads it.
define('FOG_STARTUP_ERROR', (string)(error_get_last()['message'] ?? ''));

require '../commons/base.inc.php';
new Route();
