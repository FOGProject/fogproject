<?php
/**
 * Redirects calls to service/winpe/ to the main page, so the folder never
 * lists its files (#3029 U2), as service/ipxe/index.php does.
 *
 * PHP version 7.4+
 *
 * @category Redirect
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
header('Location: ../../management/index.php', true, 308);
exit;
