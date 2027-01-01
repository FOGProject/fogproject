<?php
/**
 * The refusal of a capture that would remove files that must stay.
 *
 * PHP version 7.4+
 *
 * @category ImageProtected
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error Image::assertCapturable() throws, code 400: the image is
 * protected, its folder holds the folder of another image, or another image
 * store of the machine needs that folder. Image::assertNoOtherStore() throws
 * it when it cannot tell the last one. assertCapturable() throws it too when no
 * enabled master node can take the capture (#4429).
 *
 * Route::task() answers it with 400, as it does DeployRefused. Any other
 * exception of a group task is a 500 there, whatever its code, so the code
 * alone cannot tell the two.
 *
 * @category ImageProtected
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageProtected extends \Exception
{
}
