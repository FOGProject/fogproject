<?php
/**
 * The error StorageScripts throws when a script changed under the editor.
 *
 * PHP version 7.4+
 *
 * @category StorageScriptConflict
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error StorageScripts throws when a script changed under the editor
 * (#2322).
 *
 * The editor sends the hash of the file as it opened it. When the file on the
 * storage node no longer has that hash, or a create finds the name taken,
 * another administrator changed it first. A separate class lets the page
 * answer HTTP 409 for this case and 400 for every other refusal.
 *
 * @category StorageScriptConflict
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageScriptConflict extends \Exception
{
}
