<?php
/**
 * Moving a MAC to another host is bounded and refuses the primary MAC.
 *
 * The host MAC Addresses tab's edit dialog can move one MAC to another host:
 * HostManagement::hostMacaddressPost() handles `updatedesc` with an optional
 * `newHost`. The page's own gate checks host.edit and the SOURCE host's site
 * scope. The target is a second host, so the move must check it too, and
 * all of these must run before the write:
 *
 *   1. The target host must exist. objectInScope() passes an unknown id when
 *      no site is in use, so scope alone does not prove the host is real.
 *   2. The target must be in the user's site scope
 *      (Authorization::requirePageObjectScope('host', $newHost)). Without it
 *      a site-scoped operator could move a MAC onto any host on the server,
 *      which changes which host that machine boots as.
 *   3. The primary MAC is refused. A host with no primary MAC is not found
 *      at boot.
 *   4. The moved row is written as non-primary, so the target keeps its own
 *      primary.
 *   5. No move while either host has an active task (queued or in
 *      progress). FOG finds a booting machine by its MAC, so a move could
 *      hand the machine the target's queued deploy. Tom, 2026-12-09: "If
 *      there's any taskings active, that move should not occur." A queued
 *      snapin job counts: after a deploy its task row is complete, but the
 *      job waits for the client, which also finds its host by MAC.
 *   6. The target is not a temporary maintenance host (#3146). The answer is
 *      the one for an unknown host. maintenance-boot-db.test.php runs that.
 *
 * The handler cannot run without a session and a database, so the checks are
 * pinned POSITIONALLY inside the `updatedesc` block and before its update()
 * call, like savegroup-is-gated.test.php. A grep for the bare symbol would
 * pass on a check that had drifted below the write.
 *
 * Usage: php tests/mac-move-is-gated.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$file = $root . '/packages/web/src/Pages/HostManagement.php';
$src = file_get_contents($file);
if ($src === false) {
    fwrite(STDERR, "FAIL: cannot read $file\n");
    exit(1);
}

$fails = [];

// The `updatedesc` block: from its isset() to the next top-level action.
if (!preg_match(
    "#if \(isset\(\\\$_POST\['updatedesc'\]\)\) \{(.*?)\n        if \(isset\(\\\$_POST\['updateprimary'\]\)\)#s",
    $src,
    $m
)) {
    fwrite(STDERR, "FAIL: the updatedesc block was not found -- the gate cannot see its subject\n");
    exit(1);
}
// Comments removed, so prose that names a check cannot stand in for it.
$block = preg_replace('#^\s*//.*$#m', '', $m[1]);

// The write. Every check below must come before it.
$write = strpos($block, '->update(');
if ($write === false) {
    $fails[] = 'the updatedesc block no longer calls update() -- the gate cannot see the write';
    $write = PHP_INT_MAX;
}

$checks = [
    'the target host existence check, which also hides a temporary host' =>
        '#\$target = new Host\(\$newHost\);\s*if \(!\$target->wasFound\(\) \|\| \$target->isMaintenanceOnly\(\)\) \{\s*'
        . 'throw new \\\\Exception\(_\(\'Target host not found\'\)\);#',
    'the active task and snapin job refusal on both hosts' =>
        '#foreach \(\[\$this->obj, \$target\] as \$taskHost\) \{\s*if \(\$taskHost->getActiveTaskCount\(\) > 0\s*\|\| \$taskHost->get\(\'snapinjob\'\)->isValid\(\)\s*\) \{\s*throw#',
    'the target host scope check' =>
        "#Authorization::requirePageObjectScope\('host', \\\$newHost\);#",
    'the temporary maintenance host refusal' =>
        '#Host::assertRegularAssignments\(\[\$newHost\]\);#',
    'the primary MAC refusal' =>
        "#'primary' => \[1\]\s*\]\s*\);\s*if \(count\(\\\$isPrimary \?: \[\]\) > 0\) \{\s*throw#",
];
foreach ($checks as $name => $re) {
    if (!preg_match($re, $block, $hit, PREG_OFFSET_CAPTURE)) {
        $fails[] = "updatedesc no longer runs $name";
        continue;
    }
    if ($hit[0][1] > $write) {
        $fails[] = "$name runs after the write, so a refused move has already happened";
    }
}

// All of the move checks sit inside the branch that only runs for a move.
if (!preg_match('#if \(\$newHost > 0 && \$newHost != \$this->obj->get\(\'id\'\)\) \{#', $block)) {
    $fails[] = 'the move branch condition changed -- the gate cannot see the move';
}

// The moved row arrives as an additional MAC on the target.
if (!preg_match("#\\\$fields\['hostID'\] = \\\$newHost;\s*\\\$fields\['primary'\] = 0;#", $block)) {
    $fails[] = 'a moved MAC is no longer written as non-primary on the target host';
}

// The pickers search /<class>/names with the route's `*` wildcard. A `%`
// is decoded a second time on the server, so a term starting with two hex
// digits ("7550", "2024 Lab") matched nothing.
$jsDir = $root . '/packages/web/management/js/fog';
$pickers = 0;
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($jsDir)) as $file) {
    if (substr($file->getFilename(), -3) !== '.js') {
        continue;
    }
    $js = (string)file_get_contents($file->getPathname());
    // Either spelling: names/name=<term>, or names?filter= (#3709).
    $call = "encodeURIComponent\(\s*";
    $spelled = "#/names(?:/name='\s*\+\s*|\?filter='\s*\+\s*$call'name='\s*\+\s*)$call'(.)'#";
    if (preg_match_all($spelled, $js, $hits)) {
        foreach ($hits[1] as $wild) {
            $pickers++;
            if ($wild !== '*') {
                $fails[] = $file->getFilename() . " searches a names route with '$wild' instead of '*'";
            }
        }
    }
}
if ($pickers < 2) {
    $fails[] = 'expected the host and group pickers to search a names route -- the gate cannot see them';
}

if ($fails) {
    foreach ($fails as $fail) {
        echo "FAIL: $fail\n";
    }
    exit(1);
}
echo "PASS: moving a MAC checks the target host exists and is in scope, and refuses the primary MAC and any active task, before the write\n";
exit(0);
