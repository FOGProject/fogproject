<?php
/**
 * Helpers for a test that needs a file this process does NOT own.
 *
 * An unprivileged process cannot chown a file to another user. A user
 * namespace that maps the user to root and the subordinate ids from
 * /etc/subuid can: inside it, the process is uid 0 and may chown a file to
 * the mapped uid 1. fogForeignOwnerReexec() runs the calling test again inside
 * such a namespace when one is available. Real root needs no namespace.
 *
 * Usage, at the top of a test: fogForeignOwnerReexec($argv);
 * Then call fogChownForeign($file); false means "cannot here", and the test
 * must print an explicit SKIP line.
 *
 * PHP version 7.4+
 */

/**
 * Re-run the calling test inside a user namespace, once, when it can chown.
 *
 * Returns when no re-exec is needed or possible. Exits with the child's
 * status when the child ran.
 *
 * @param array $argv the calling test's argv
 *
 * @return void
 */
function fogForeignOwnerReexec(array $argv): void
{
    if (0 === posix_geteuid() || '1' === getenv('FOG_NS_REEXEC')) {
        return;
    }
    $probe = 'unshare --map-root-user --map-auto true >/dev/null 2>&1';
    system($probe, $rc);
    if (0 !== $rc) {
        return;
    }
    $cmd = 'FOG_NS_REEXEC=1 unshare --map-root-user --map-auto '
        . escapeshellarg(PHP_BINARY);
    foreach ($argv as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    passthru($cmd, $status);
    exit($status);
}

/**
 * Make a file belong to another user.
 *
 * @param string $file the file
 *
 * @return bool false when this environment cannot do it
 */
function fogChownForeign(string $file): bool
{
    if (!function_exists('posix_geteuid')) {
        return false;
    }
    if (!@chown($file, 1)) {
        return false;
    }
    clearstatcache(true, $file);
    return fileowner($file) !== posix_geteuid();
}
