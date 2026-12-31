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
 *   - a pending host is not refused by the host check (falseTasking path).
 *   - the permission refusal wins over the scope refusal.
 *   - the image half: an image out of scope is refused (registered and
 *     unregistered host), another image is not, and the image list hides it.
 *     Core SiteScope has no `image` node, so image scoping comes from
 *     plugins; the harness stub plays that plugin (`outOfScopeImages`).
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
            'image' => ['id' => 1, 'name' => 'img', 'isEnabled' => 1],
        ],
        'printTasks' => true,
        'taskTypes' => [1, 8],
    ];
}

$branches = [
    'qihost' => ['qihost' => '1', 'imageID' => '1'],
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

// A host with no record: the menu skips the host check and images it through
// falseTasking(). The real objectInScope() answers true for id < 1; the stub
// is told to answer false (`zeroIdOutOfScope`), so only the menu's own
// isValid() early return keeps this host from being refused.
$out = scopeRender(
    scopePost(
        $branches['qihost'],
        ['host' => [], 'regMenu' => ['fog.deployimage' => 0],
            'zeroIdOutOfScope' => true]
    )
);
$check(
    false === strpos($out, $refusal)
    && false !== strpos($out, 'fogtoken='),
    'qihost on an unregistered host: no host check, imaged through falseTasking',
    $out
);
// A pending host has an id, and the stub lists it out of scope. It makes no
// host-bound task, so it is not refused either.
$out = scopeRender(
    scopePost(
        $branches['qihost'],
        ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
            'regMenu' => ['fog.deployimage' => 6],
            'outOfScopeHosts' => [1]]
    )
);
$check(
    false === strpos($out, $refusal)
    && false !== strpos($out, 'fogtoken='),
    'qihost on a pending host out of scope: no host check, imaged through falseTasking',
    $out
);

// The task type permission wins: an account with neither gets the
// permission line and no scope line.
foreach ($branches as $label => $post) {
    $types = ['qihost' => 1, 'sessionJoin' => 8, 'fwTask update' => 30];
    $out = scopeRender(
        scopePost(
            $post,
            ['denyTypes' => [$types[$label]], 'outOfScopeHosts' => [1]]
        )
    );
    $check(
        false !== strpos($out, 'echo That account may not start')
        && false === strpos($out, $refusal)
        && [] === scopeTasks($out),
        "$label: the permission refusal comes before the scope refusal",
        $out
    );
}

// The image half (#2641). Core SiteScope has no `image` node, so an image is
// scoped by a plugin; the harness stub plays that plugin with
// `outOfScopeImages`, answering the same Authorization::objectInScope() call
// BootPin::imageInScope() makes for a user.
$imageRefusal = 'echo That image is not in a site this account manages.';
$regDeploy = ['regMenu' => ['fog.deployimage' => 0]];
$out = scopeRender(scopePost($branches['qihost'], ['outOfScopeImages' => [1]]));
$check(
    false !== strpos($out, $imageRefusal) && [] === scopeTasks($out),
    'qihost: an image out of scope is refused for a registered host, no task',
    $out
);
$out = scopeRender(
    scopePost(
        $branches['qihost'],
        ['host' => [], 'outOfScopeImages' => [1]] + $regDeploy
    )
);
$check(
    false !== strpos($out, $imageRefusal) && false === strpos($out, 'fogtoken='),
    'qihost: an image out of scope is refused for an unregistered host, no token',
    $out
);
$out = scopeRender(scopePost($branches['qihost'], ['outOfScopeImages' => [2]]));
$check(
    false === strpos($out, $imageRefusal) && 1 === count((array)scopeTasks($out)),
    'qihost: a different image out of scope does not refuse this one',
    $out
);
// Both image questions carry the signed-in account's id (the stub account is
// 1). A call with no user would only check the image exists, so an
// out-of-scope image would pass.
$scopeCalls = function ($out) {
    return 1 === preg_match('/^#scopecalls (.*)$/m', $out, $m)
        ? json_decode($m[1], true)
        : null;
};
$out = scopeRender(scopePost($branches['qihost'], ['printScopeCalls' => true]));
$calls = $scopeCalls($out);
$check(
    [[1, 1]] === ($calls['image'] ?? null),
    'qihost: the image check receives the signed-in account id',
    $out
);
$out = scopeRender(
    scopePost(
        ['imageID' => ''] + $branches['qihost'],
        ['settings' => ['FOG_IMAGE_LIST_MENU' => '1'], 'printScopeCalls' => true]
    )
);
$calls = $scopeCalls($out);
$listCalls = (array)($calls['image'] ?? []);
$check(
    [] !== $listCalls
    && [] === array_filter($listCalls, function ($c) {
        return 1 !== $c[1];
    }),
    'the image list asks the rule once per image, as the signed-in account',
    $out
);
// Each image block ends with its own jump. A machine with net1 to net7 takes
// none of the NIC jumps, and would run on into the next block and post no
// image at all.
preg_match_all('/^:image\d+\n(?:(?!:).*\n)*/m', $out, $blocks);
$check(
    [] !== $blocks[0]
    && [] === preg_grep('/\ngoto bootme\n$/', $blocks[0], PREG_GREP_INVERT),
    'the image list: every image block ends with goto bootme',
    $out
);
// Join Multicast to an existing session: the session's image has to be in the
// account's scope (#2641). The session is image 2; the account's own host
// image is 1, so a refusal cannot come from the host's image.
$joinPost = [
    'sessionJoin' => '1', 'sessname' => 'lab',
];
$joinSess = ['id' => 7, 'name' => 'lab', 'image' => 2];
$sessRefusal = "echo That session's image is not in a site this account manages.";
$joinHosts = [
    'registered' => [],
    'unregistered' => ['host' => [], 'regMenu' => ['fog.multijoin' => 0]],
];
foreach ($joinHosts as $kind => $hostSc) {
    $out = scopeRender(
        scopePost(
            $joinPost,
            $hostSc + [
                'joinSession' => $joinSess, 'outOfScopeImages' => [2],
                'printScopeCalls' => true,
            ]
        )
    );
    $calls = $scopeCalls($out);
    $check(
        false !== strpos($out, "$sessRefusal\nsleep 15\n")
        && [[2, 1]] === ($calls['image'] ?? null)
        && [] === scopeTasks($out) && false === strpos($out, 'fogtoken='),
        "sessionJoin: a session image out of scope is refused ($kind host), no task, no join",
        $out
    );
    $out = scopeRender(
        scopePost(
            $joinPost,
            $hostSc + ['joinSession' => $joinSess, 'printScopeCalls' => true]
        )
    );
    $calls = $scopeCalls($out);
    $joined = 'registered' === $kind
        ? 1 === count((array)scopeTasks($out))
        : false !== strpos($out, 'fogtoken=');
    $check(
        false === strpos($out, $sessRefusal) && $joined
        && [[2, 1]] === ($calls['image'] ?? null),
        "sessionJoin: a session image in scope joins ($kind host), checked as account 1",
        $out
    );
}
// The join hands over the session itself, not only its name: two sessions can
// have one name. In JSON the session is an object, and a join by name is true.
$out = scopeRender(scopePost($joinPost, ['joinSession' => $joinSess, 'printPackageArgs' => true]));
$args = 1 === preg_match('/^#package-args (.*)$/m', $out, $m) ? json_decode($m[1], true) : null;
$check(is_array($args[0][8] ?? null), 'sessionJoin: the tasking gets the session, not only its name', $out);
// The name of an archived session joins it: not an older Current session of
// that name, and not the "create it" prompt, which would start Current. A
// session made from a task form has no size.
$archivedLab = ['id' => 9, 'name' => 'lab', 'image' => 1, 'archiveGeneration' => 0, 'sessclients' => 0];
foreach (['alone' => ['joinSession' => $archivedLab], 'beside a Current one' => ['joinSession' => $joinSess, 'moreSessions' => [$archivedLab]]] as $what => $sessions) {
    $out = scopeRender(scopePost($joinPost, $sessions + ['printPackageArgs' => true]));
    $args = 1 === preg_match('/^#package-args (.*)$/m', $out, $m) ? json_decode($m[1], true) : null;
    $check(9 === ($args[0][8]['id'] ?? null) && 1 === count($args), "sessionJoin: an archived session $what is the one joined", $out);
}
$out = scopeRender(
    scopePost($joinPost, $joinHosts['unregistered'] + ['joinSession' => $archivedLab, 'outOfScopeImages' => [1]])
);
$check(false !== strpos($out, $sessRefusal), 'sessionJoin: a machine with no host finds the archived session too, and its scope is checked', $out);
// A session whose image row is gone (id 0) has no image to scope: no site
// refusal, the old behavior.
$out = scopeRender(
    scopePost(
        $joinPost,
        [
            'joinSession' => ['id' => 7, 'name' => 'lab', 'image' => 0],
            'outOfScopeImages' => [1, 2], 'printScopeCalls' => true,
        ]
    )
);
$calls = $scopeCalls($out);
$check(
    false === strpos($out, $sessRefusal) && [] === ($calls['image'] ?? null),
    'sessionJoin: a session with no image is not refused for its site',
    $out
);
// Create Session: the session multicasts the host's own image (1), which has
// to be in the account's scope.
$createPost = $branches['sessionJoin'];
$createPost['sessminutes'] = '5';
$createRefusal = 'echo That image is not in a site this account manages.';
$out = scopeRender(
    scopePost($createPost, ['outOfScopeImages' => [1], 'printScopeCalls' => true])
);
$calls = $scopeCalls($out);
$check(
    false !== strpos($out, $createRefusal) && [] === scopeTasks($out)
    && [[1, 1]] === ($calls['image'] ?? null),
    'Create Session: the host image out of scope is refused, no task, as account 1',
    $out
);
$out = scopeRender(scopePost($createPost, ['printScopeCalls' => true]));
$calls = $scopeCalls($out);
$check(
    false === strpos($out, $createRefusal) && 1 === count((array)scopeTasks($out))
    && [[1, 1]] === ($calls['image'] ?? null),
    'Create Session: the host image in scope creates the session, as account 1',
    $out
);
// The join goes by name inside the host's own storage group
// (Host::createImagePackage()), so the session the menu checked is not
// always the one joined. Every joinable session with the name is checked.
// Create Session onto a name an out-of-scope session already uses: the
// host's image (1) is in scope, the existing session's image (2) is not.
$out = scopeRender(
    scopePost(
        $createPost,
        ['joinSession' => $joinSess, 'outOfScopeImages' => [2], 'printScopeCalls' => true]
    )
);
$calls = $scopeCalls($out);
$check(
    false !== strpos($out, $sessRefusal) && [] === scopeTasks($out)
    && in_array([2, 1], (array)($calls['image'] ?? []), true),
    'Create Session: a name an out-of-scope session uses is refused, no task',
    $out
);
// Two sessions named "lab": the one the menu finds first (7, image 1) is in
// scope, the other (8, image 2) is not. The check reads every session with
// the name, so the fixture needs no storage group.
$out = scopeRender(
    scopePost(
        $joinPost,
        [
            'joinSession' => ['id' => 7, 'name' => 'lab', 'image' => 1],
            'moreSessions' => [['id' => 8, 'name' => 'lab', 'image' => 2]],
            'outOfScopeImages' => [2], 'printScopeCalls' => true,
        ]
    )
);
$calls = $scopeCalls($out);
$check(
    false !== strpos($out, $sessRefusal) && [] === scopeTasks($out)
    && in_array([2, 1], (array)($calls['image'] ?? []), true),
    'sessionJoin: a second session with the name and an out-of-scope image is refused',
    $out
);
// The menu reads the session name as plain text, like the join
// (Host::namedSessionFilter()): the value is in a list in each read.
preg_match_all(
    '/Route::getList\(\s*\'multicastsession\',\s*\[\s*\'name\' => (\S+),/',
    (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php'),
    $nameReads
);
$check(
    ['[$sessname]', '[$name]'] === $nameReads[1],
    'the menu reads the session name as plain text, like the join; got ' . json_encode($nameReads[1])
);
// The list shows the images the account may deploy and hides the others.
$list = ['imageID' => ''] + $branches['qihost'];
$out = scopeRender(
    scopePost($list, ['settings' => ['FOG_IMAGE_LIST_MENU' => '1']])
);
$check(
    false !== strpos($out, 'item image1 Win11 (1)')
    && false !== strpos($out, 'item image2 Ubuntu (2)'),
    'the image list shows every image when none is out of scope (control)',
    $out
);
$out = scopeRender(
    scopePost(
        $list,
        ['settings' => ['FOG_IMAGE_LIST_MENU' => '1'], 'outOfScopeImages' => [2]]
    )
);
$check(
    false !== strpos($out, 'item image1 Win11 (1)')
    && false === strpos($out, 'Ubuntu'),
    'the image list hides an image out of scope',
    $out
);

$archiveSubmit = $branches['qihost'] + ['archiveGeneration' => '0'];
$out = scopeRender(scopePost($archiveSubmit));
$check(
    false !== strpos($out, 'Archived deployment from PXE is disabled') && [] === scopeTasks($out),
    'Deploy Image refuses an explicit archive with the default-off setting',
    $out
);
$out = scopeRender(scopePost($archiveSubmit, ['outOfScopeHosts' => [1]]));
$check(
    false !== strpos($out, $refusal) && [] === scopeTasks($out),
    'Deploy Image checks host scope before evaluating the generation',
    $out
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
