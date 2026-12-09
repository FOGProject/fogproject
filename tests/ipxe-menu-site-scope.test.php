<?php
/**
 * A task made from the iPXE console login honors the account's site scope
 * (#2641).
 *
 * THE RISK. After a console login, IpxeBootMenu::verifyCreds() makes a task
 * in three branches: qihost (Deploy Image), sessionJoin (Join Multicast) and
 * fwTask (Firmware). The web UI and the REST API refuse a host outside the
 * account's site scope. If the menu did not, an account limited to site A
 * could image, join or flash a host in site B by typing its console login at
 * that host's PXE menu.
 *
 * WHAT THIS PINS, by rendering the real IpxeBootMenu through
 * tests/lib/bootmenu-render.php and tests/lib/bootmenu-harness.php, one
 * scenario in each process:
 *   - each branch, with the host out of scope: the refusal line is printed,
 *     and no task is created (the harness records every
 *     createImagePackage() call) and no token is issued.
 *   - each branch, with the host in scope: the task is made as before.
 *   - a qihost on an unregistered host (no record, id below 1): objectInScope()
 *     answers true for it, so the falseTasking() path is unchanged.
 *   - a host in a scope the scenario does not list stays in scope: only the
 *     listed host is refused.
 *
 * WHAT THIS DOES NOT COVER. The harness stub of Authorization::objectInScope()
 * answers from the scenario. The real method, with its hook and its site
 * rules, has its own tests; this one pins that the menu asks it.
 *
 * Usage: php tests/ipxe-menu-site-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function scopeRender(array $scenario)
{
    global $renderer, $classFile;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = shell_exec($cmd);
    return null === $out ? '' : (string)$out;
}

/**
 * The tasks the menu asked the host to create, from the `#tasks` line.
 *
 * @param string $out the render
 *
 * @return array|null null when the line is missing
 */
function scopeTasks($out)
{
    return 1 === preg_match('/^#tasks (.*)$/m', $out, $m)
        ? json_decode($m[1], true)
        : null;
}

/**
 * A console login posting one of the three task branches, from host 1.
 *
 * @param array $post   the branch's own fields
 * @param array $more   scenario fields that replace the defaults
 *
 * @return array
 */
function scopePost(array $post, array $more = [])
{
    return $more + [
        'request' => $post + [
            'arch' => 'x86_64', 'platform' => 'bios',
            'username' => 'menuuser', 'password' => 'x',
        ],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'login' => true,
        'host' => [
            'id' => 1, 'name' => 'testhost',
            'image' => ['id' => 5, 'name' => 'img', 'isEnabled' => 1],
        ],
        'printTasks' => true,
        'taskTypes' => [1, 8],
    ];
}

$branches = [
    'qihost' => ['qihost' => '1', 'imageID' => '5'],
    'sessionJoin' => [
        'sessionJoin' => '1', 'sessname' => 'lab', 'sessclients' => '2',
        'sessminutes' => '1',
    ],
    'fwTask update' => ['fwTask' => '1', 'fwtype' => 'update'],
];
$refusal = 'echo This host is not in a site this account manages.';

$results = [];
$renders = [];
$check = function ($ok, $label, $render = '') use (&$results, &$renders) {
    $results[] = [(bool)$ok, $label];
    if ('' !== $render) {
        $renders[$label] = $render;
    }
};

foreach ($branches as $label => $post) {
    // Control: in scope, the task is made as before.
    $out = scopeRender(scopePost($post));
    $tasks = scopeTasks($out);
    $check(
        is_array($tasks) && 1 === count($tasks)
        && false === strpos($out, $refusal),
        "$label: a host in scope gets its task",
        $out
    );
    // The host is out of scope: the refusal, and nothing else.
    $out = scopeRender(scopePost($post, ['outOfScopeHosts' => [1]]));
    $check(
        false !== strpos($out, $refusal)
        && [] === scopeTasks($out)
        && false === strpos($out, 'fogtoken='),
        "$label: a host out of scope is refused, no task and no token",
        $out
    );
    // Only the listed host is refused.
    $out = scopeRender(scopePost($post, ['outOfScopeHosts' => [2]]));
    $check(
        is_array(scopeTasks($out)) && 1 === count(scopeTasks($out))
        && false === strpos($out, $refusal),
        "$label: a different host being out of scope does not refuse this one",
        $out
    );
}

// A host with no record has no id to scope: it is imaged as before.
$out = scopeRender(
    scopePost(
        $branches['qihost'],
        ['host' => [], 'regMenu' => ['fog.deployimage' => 0],
            'outOfScopeHosts' => [1]]
    )
);
$check(
    false === strpos($out, $refusal)
    && false !== strpos($out, 'fogtoken='),
    'qihost on an unregistered host: the scope check does not apply (falseTasking)',
    $out
);

// The scope check comes after the task type check in each branch.
$src = (string)file_get_contents($classFile);
$at = strpos($src, 'function verifyCreds');
$body = false === $at ? '' : substr($src, $at);
$check(
    3 === preg_match_all(
        '/_mayStart\([^)]*\)\) \{\s*return;\s*\}\s*if \(\$this->_refuseOutOfScope\(\$tmpUser\)\) \{\s*return;\s*\}/',
        $body
    ),
    'qihost, sessionJoin and fwTask each ask _refuseOutOfScope right after _mayStart'
);

$failed = 0;
foreach ($results as $r) {
    if ($r[0]) {
        continue;
    }
    $failed++;
    echo 'FAIL: ' . $r[1] . "\n";
}
if ($failed) {
    foreach ($renders as $what => $out) {
        foreach ($results as $r) {
            if (!$r[0] && $r[1] === $what) {
                echo "--- render, $what ---\n" . substr($out, -1500) . "\n";
            }
        }
    }
    echo "\n$failed of " . count($results) . " checks failed\n";
    exit(1);
}
echo 'ok  ' . count($results) . " checks passed\n";
exit(0);
