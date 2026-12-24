<?php
/**
 * Gets version information
 *
 * PHP version 7.4+
 *
 * @category Mainversion
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/**
 * Gets version information
 *
 * @category Mainversion
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Util\VersionLabel;

require '../commons/base.inc.php';
if (FOGCore::hasRequestParam('vo')) {
    die(FOG_VERSION);
}
ignore_user_abort(true);
set_time_limit(0);
$url = 'https://fogproject.org/version/index.php';
$data = ['version' => FOG_VERSION];
$res = $FOGURLRequests->process(
    $url,
    'POST',
    $data
);
$res = array_shift($res);
if (is_string($res)) {
    $res = VersionLabel::withoutBuilds($res);
}
$res = json_encode($res);
echo $res;
exit;
