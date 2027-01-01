<?php
/**
 * Pins the shape of the Replace Existing Host endpoint (#3049).
 *
 * THE RISK. service/replacehost.php takes a FOG login from FOS and rewrites a
 * host's hardware identity. Each guard has to run, and in the right order:
 * the login before any host is read, the permission and the site scope
 * before the host is touched, the Deploy permission before a deploy, and
 * every agent seat removed BEFORE the transaction (Seat::remove() commits
 * the open one). A refactor that moves one of them can turn a check into
 * dead code with no test failing.
 *
 * WHAT THIS PINS, from the source with comments removed:
 *  - replacehost.php declares FOG_MACHINE_REQUEST and builds HostReplace.
 *  - HostReplace authenticates before it reads a host.
 *  - It asks can('host.edit') and objectInScope('host', ..) with an (int)
 *    user id, because a null id reads as "no principal" on this endpoint.
 *  - canTaskType() runs before every queueDeploy().
 *  - Seat::remove() comes before START TRANSACTION.
 *  - The credentials never go through stripAndDecode().
 *  - The login shares the checkcredentials lockout.
 *  - inventory.php opens the tokenless window from replacedAt().
 *
 * DB-free, so it runs in tests/run-all.sh.
 *
 * Usage: php tests/host-replace-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

/**
 * The code of a PHP file with its comments removed.
 *
 * @param string $path the file
 *
 * @return string
 */
function hreCode($path)
{
    $src = (string)@file_get_contents($path);
    $out = '';
    foreach (token_get_all($src) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= $token[1];
        } else {
            $out .= $token;
        }
    }
    return $out;
}

$service = hreCode($web . '/service/replacehost.php');
$class = hreCode($web . '/src/Boot/HostReplace.php');
$inventory = hreCode($web . '/service/inventory.php');

$t->check('replacehost.php exists', '' !== $service);
$t->check('HostReplace exists', '' !== $class);
$t->check(
    "replacehost.php declares FOG_MACHINE_REQUEST",
    false !== strpos($service, "define('FOG_MACHINE_REQUEST', true)")
);
$t->check(
    'replacehost.php constructs HostReplace',
    1 === preg_match('/new\s+HostReplace\s*\(/', $service)
);

// The order inside _run(): the login, the permission, the target.
$run = (string)substr($class, (int)strpos($class, 'function _run('));
$posAuth = strpos($run, '$this->_authenticate()');
$posTarget = strpos($run, '$this->_target(');
$posNew = strpos($run, 'new Host(');
$t->check(
    'the login runs before any host is read',
    false !== $posAuth
        && (false === $posTarget || $posAuth < $posTarget)
        && (false === $posNew || $posAuth < $posNew)
);
$t->check(
    'the class authenticates with User::authenticate()',
    1 === preg_match('/->authenticate\(\s*\$username,\s*\$password\s*\)/', $class)
);
$t->check(
    'host.edit is asked before the target is read',
    false !== strpos($class, "Authorization::can('host.edit'")
        && strpos($run, '_mayEditHosts()') < strpos($run, '_target(')
);
$t->check(
    "objectInScope('host', ..) is called with an (int) user id",
    1 === preg_match(
        "/objectInScope\(\s*'host',\s*\\\$hostID,\s*\(int\)/",
        $class
    )
);
$t->check(
    'the credentials are decoded with decodeCredential(), never stripAndDecode()',
    false !== strpos($class, 'decodeCredential(')
        && false === stripos($class, 'stripAndDecode')
);
$t->check(
    'the login uses the shared lockout (locked, recordBad, clear)',
    false !== strpos($class, 'LoginRateLimit::locked(')
        && false !== strpos($class, 'LoginRateLimit::recordBad(')
        && false !== strpos($class, 'LoginRateLimit::clear(')
);

// Every queueDeploy() is behind canTaskType().
$deploys = [];
$offset = 0;
while (false !== ($at = strpos($class, 'queueDeploy(', $offset))) {
    $deploys[] = $at;
    $offset = $at + 1;
}
$gate = strpos($class, 'canTaskType(');
$t->check(
    'canTaskType() precedes queueDeploy()',
    false !== $gate && 1 === count($deploys) && $gate < $deploys[0]
);
$t->check(
    'the deploy step asks _mayDeploy() just before queueDeploy()',
    1 === preg_match(
        '/_mayDeploy\(\$Host->get\(\'imageID\'\)\)[^;]*\)\s*\{[^}]*\}\s*else\s*\{\s*try\s*\{\s*Registration::queueDeploy\(/s',
        $class
    )
);

// The seats go before the transaction.
$posSeat = strpos($class, 'Seat::remove(');
$posTx = strpos($class, "'START TRANSACTION'");
$t->check(
    'Seat::remove() comes before START TRANSACTION',
    false !== $posSeat && false !== $posTx && $posSeat < $posTx
);

// The firmware and MAC guards run again under the row lock.
$swap = (string)substr($class, (int)strpos($class, 'FOR UPDATE'));
$t->check(
    'the guards run again after the row lock',
    false !== strpos($swap, '_assertNoActiveTask(')
        && false !== strpos($swap, '_assertMacsFree(')
        && false !== strpos($swap, '_assertFirmwareFree(')
        && false !== strpos($swap, '_assertConfirmed(')
);
$t->check(
    'a replace is a POST only',
    false !== strpos($class, "'POST' !== (\$_SERVER['REQUEST_METHOD']")
);

// inventory.php: the window from the time of the replace.
$t->check(
    'inventory.php opens the tokenless window from HostReplace::replacedAt()',
    false !== strpos($inventory, 'HostReplace::replacedAt(')
);

$t->finish();
