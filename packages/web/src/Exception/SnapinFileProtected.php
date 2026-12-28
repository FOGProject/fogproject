<?php
/**
 * The refusal of an upload that would replace a file that must stay.
 *
 * PHP version 7.4+
 *
 * @category SnapinFileProtected
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error Snapin::assertFileFree() throws, code 409: a snapin in Recently
 * Deleted needs the file, or FOG could not check that (#3910). Also the one of
 * Snapin::takeBackDeletes(): FOG deletes an old file of this name now.
 *
 * It is not a DuplicateKey: no snapin row names the file, and its text says
 * what to do. The text can be shown to the user as it is.
 *
 * @category SnapinFileProtected
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinFileProtected extends \Exception
{
}
