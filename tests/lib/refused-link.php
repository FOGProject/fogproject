<?php
/**
 * Stands in for link() inside FOG\Net, so a test can have the kernel refuse a
 * hard link as fs.protected_hardlinks does. Off until the test sets
 * $GLOBALS['fogLinkRefused'].
 */

namespace FOG\Net;

/**
 * link(), or false while the test refuses it.
 *
 * @param string $target the existing file
 * @param string $link   the new name
 *
 * @return bool
 */
function link(string $target, string $link): bool
{
    return empty($GLOBALS['fogLinkRefused']) && \link($target, $link);
}
