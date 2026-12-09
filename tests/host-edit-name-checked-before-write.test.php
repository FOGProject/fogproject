<?php
/**
 * A host-edit tab refuses a host whose stored name breaks the hostname rule
 * BEFORE the tab writes anything (#2635).
 *
 * Host::save() refuses such a name, but it runs after the tab. Several tabs
 * write their own rows first (MAC add, delete, move), so on a host whose name
 * predates the rule the write stuck and the user saw "Host is not valid!".
 *
 * The handler needs a session and a database, so the check is pinned
 * POSITIONALLY: inside HostManagement::editPost()'s closure, before the tab
 * switch, and exempting only host-general (the tab that renames the host).
 */

$file = __DIR__ . '/../packages/web/src/Pages/HostManagement.php';
$src = file_get_contents($file);
if (false === $src) {
    fwrite(STDERR, "FAIL: cannot read $file\n");
    exit(1);
}

// The closure handed to handleEditPost() for hosts: from 'HOST_EDIT' to the
// end of its tab switch.
$start = strpos($src, "'HOST_EDIT',");
if (false === $start) {
    fwrite(STDERR, "FAIL: no HOST_EDIT handleEditPost() call\n");
    exit(1);
}
$switch = strpos($src, 'switch ($tab) {', $start);
if (false === $switch) {
    fwrite(STDERR, "FAIL: no tab switch after HOST_EDIT\n");
    exit(1);
}
$before = substr($src, $start, $switch - $start);
// Comments may mention the names; only code counts.
$code = preg_replace(['#//[^\n]*#', '#/\*.*?\*/#s'], '', $before);

$guard = "#if \\('host-general' !== \\\$tab && !\\\$this->obj->isHostnameSafe\\(\\)\\) \\{\\s*throw#";
if (!preg_match($guard, $code)) {
    fwrite(
        STDERR,
        "FAIL: the host-edit closure no longer refuses an unsafe stored name"
        . " (all tabs but host-general) before the tab switch\n"
    );
    exit(1);
}

echo "PASS: a host-edit tab refuses an unsafe stored host name before it writes\n";
