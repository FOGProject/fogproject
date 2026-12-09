<?php
/**
 * The iPXE product key write needs a login, host.edit and site scope (#2645).
 *
 * THE RISK. The fog.keyreg item asks for a login, then the key is posted to
 * boot.php in a second request. That second request used to carry no
 * username, and the constructor sent any `key=` to keyset(), which wrote
 * hostProductKey on the host the MAC named: no login, no permission, no site
 * scope.
 *
 * WHAT THIS PINS, by rendering the real IpxeBootMenu through
 * tests/lib/bootmenu-render.php, one scenario in each process:
 *   - the key prompt carries the login on the key hop.
 *   - a key posted with no username is refused and nothing is written.
 *   - a key with a wrong password is refused and nothing is written.
 *   - a valid login without host.edit is refused and nothing is written.
 *   - a host out of the account's site scope is refused and nothing is
 *     written.
 *   - a valid login with host.edit on a host in scope writes the key.
 *   - an empty key clears the stored key; an invalid key says "Failed to
 *     change key" and writes nothing.
 *   - a pending host is refused and nothing is written.
 *
 * WHAT THIS DOES NOT COVER. The harness stubs Authorization::objectInScope()
 * and the account's can(); this pins that the menu asks them, in order.
 *
 * Usage: php tests/ipxe-keyset-login.test.php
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
function keyRender(array $scenario)
{
    global $renderer, $classFile;
    $out = shell_exec(
        sprintf(
            '%s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($renderer),
            escapeshellarg((string)json_encode($scenario)),
            escapeshellarg($classFile)
        )
    );
    return null === $out ? '' : (string)$out;
}

/**
 * The host writes the menu made, from the `#harness-writes` line.
 *
 * @param string $out the render
 *
 * @return array|null null when nothing was written
 */
function keyWrites($out)
{
    return 1 === preg_match('/^#harness-writes (.*)$/m', $out, $m)
        ? json_decode($m[1], true)
        : null;
}

/**
 * A scenario posting the key hop, from host 1.
 *
 * @param array $request fields that replace the defaults of the request
 * @param array $more    scenario fields
 *
 * @return array
 */
function keyScenario(array $request, array $more = [])
{
    return $more + [
        'request' => $request + [
            'arch' => 'x86_64', 'platform' => 'bios',
            'username' => 'menuuser', 'password' => 'x',
            'key' => 'BBBBB-CCCCC-DDDDD-FFFFF-GGGGG',
        ],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'login' => true,
        'host' => ['id' => 1, 'name' => 'testhost'],
    ];
}

$good = 'BBBBB-CCCCC-DDDDD-FFFFF-GGGGG';
$results = [];
$renders = [];
$check = function ($ok, $label, $render = '') use (&$results, &$renders) {
    $results[] = [(bool)$ok, $label];
    if ('' !== $render) {
        $renders[$label] = $render;
    }
};

// The key prompt carries the login on the key hop, as a session join does.
$out = keyRender(
    [
        'request' => [
            'arch' => 'x86_64', 'platform' => 'bios',
            'username' => 'menuuser', 'password' => 'x', 'keyreg' => '1',
        ],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'login' => true,
        'host' => ['id' => 1, 'name' => 'testhost'],
    ]
);
$check(
    false !== strpos($out, "param key \${key}\n")
    && false !== strpos($out, "param username \${username}\n")
    && false !== strpos($out, "param password \${password}\n"),
    'keyreg: the key prompt posts the username and password back',
    $out
);

// No username: the old anonymous write.
$out = keyRender(
    [
        'request' => [
            'arch' => 'x86_64', 'platform' => 'bios', 'key' => $good,
        ],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'login' => false,
        'host' => ['id' => 1, 'name' => 'testhost'],
    ]
);
$check(
    null === keyWrites($out)
    && false !== strpos($out, 'echo Sign in to update the product key.'),
    'a key posted with no username is refused and nothing is written',
    $out
);

// A wrong password.
$out = keyRender(keyScenario([], ['badLogin' => true]));
$check(
    null === keyWrites($out)
    && false !== strpos($out, 'echo Invalid login!'),
    'a key with a wrong password is refused and nothing is written',
    $out
);

// A valid login without host.edit.
$out = keyRender(keyScenario([], ['denyPerms' => ['host.edit']]));
$check(
    null === keyWrites($out)
    && false !== strpos($out, 'echo That account may not edit hosts.'),
    'a valid login without host.edit is refused and nothing is written',
    $out
);

// The host is outside the account's site scope.
$out = keyRender(keyScenario([], ['outOfScopeHosts' => [1]]));
$check(
    null === keyWrites($out)
    && false !== strpos(
        $out,
        'echo This host is not in a site this account manages.'
    ),
    'a host out of the account\'s site scope is refused and nothing is written',
    $out
);

// The permission refusal comes before the scope refusal.
$out = keyRender(
    keyScenario([], ['denyPerms' => ['host.edit'], 'outOfScopeHosts' => [1]])
);
$check(
    null === keyWrites($out)
    && false !== strpos($out, 'echo That account may not edit hosts.')
    && false === strpos($out, 'not in a site this account manages'),
    'the permission refusal comes before the scope refusal',
    $out
);

// A different host out of scope does not refuse this one.
$out = keyRender(keyScenario([], ['outOfScopeHosts' => [2]]));
$w = keyWrites($out);
$check(
    is_array($w) && 1 === count($w),
    'a different host being out of scope does not refuse this one',
    $out
);

// Valid, host.edit, in scope: the key is written, formatted.
$out = keyRender(keyScenario([]));
$w = keyWrites($out);
$check(
    is_array($w) && 1 === count($w)
    && ['id' => 1] === $w[0]['where']
    && ['productKey' => $good] === $w[0]['set']
    && false !== strpos($out, 'echo Successfully changed key'),
    'a valid login with host.edit on a host in scope writes the key',
    $out
);

// An empty key clears.
$out = keyRender(keyScenario(['key' => '']));
$w = keyWrites($out);
$check(
    is_array($w) && 1 === count($w)
    && ['productKey' => ''] === $w[0]['set']
    && false !== strpos($out, 'echo Successfully changed key'),
    'an empty key clears the stored key',
    $out
);

// An invalid key.
$out = keyRender(keyScenario(['key' => 'not-a-key']));
$check(
    null === keyWrites($out)
    && false !== strpos($out, 'echo Failed to change key'),
    'an invalid key says Failed to change key and writes nothing',
    $out
);

// A pending host gets no write, even for an account that may edit hosts.
$out = keyRender(keyScenario([], ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1]]));
$check(
    null === keyWrites($out)
    && false !== strpos($out, 'echo This host must be registered before its product key can be set.'),
    'a pending host with a valid login, host.edit and a key is refused and nothing is written',
    $out
);

$fail = 0;
foreach ($results as [$ok, $label]) {
    echo ($ok ? 'ok: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) {
        $fail++;
        if (isset($renders[$label])) {
            echo "--- render ---\n" . $renders[$label] . "\n";
        }
    }
}
exit($fail ? 1 : 0);
