<?php
/**
 * The background picture of the network boot menu, with the server color and
 * the server line when they are on (#4175).
 *
 * PHP version 7.4+
 *
 * @category Boot
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Boot\MenuBackground;

/*
 * A machine entry point: the caller is iPXE, which holds no user. Declared per
 * file -- see Authorization::_hasNoPrincipal(). It takes no input. With no
 * picture to send, it answers 404, or 500 when the drawing fails. iPXE then
 * uses the text console, with colors that are readable there.
 */
define('FOG_MACHINE_REQUEST', true);

require '../../commons/base.inc.php';
$background = MenuBackground::current();
$png = $background->picture();
// base.inc.php buffers the output through Initiator::sanitizeOutput(), which
// collapses whitespace. That breaks a picture, so every buffer is closed.
while (ob_get_level() > 0) {
    ob_end_clean();
}
if ('' === $png) {
    http_response_code('background.php' === $background->file() ? 500 : 404);
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
echo $png;
