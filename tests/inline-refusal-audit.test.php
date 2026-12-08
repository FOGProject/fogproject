<?php
/**
 * Page handlers that refuse with can() then jsonSend(403) now write a DENIED
 * audit row (#2559), and refuse exactly as before.
 *
 * These handlers answer through jsonSend(), which exits, so each runs in a
 * child process of this script (the method of group-target-hosts.test.php).
 * The child boots the harness, fakes only the database, gives user 7 the
 * permissions in argv[2], and calls the real handler. At shutdown it prints
 * the status code, the body, and how many DENIED audit rows named the
 * permission.
 *
 *   - UserManagement::userAPITokenListPost() needs apitoken.view;
 *   - NetworkManagement::netprofilesexport() needs settings.view.
 *
 * Without the permission: status 403, the old body, one DENIED row.
 * With it: the handler gets past the gate, and no DENIED row is written.
 *
 * Usage: php tests/inline-refusal-audit.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\User;
use FOG\Pages\NetworkManagement;
use FOG\Pages\UserManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

if (isset($argv[1]) && in_array($argv[1], ['apitoken', 'profile'], true)) {
    FogTestHarness::boot('inline-refusal-audit-child');
    $db = FogTestHarness::fakeDb();
    $perm = 'apitoken' === $argv[1] ? 'apitoken.view' : 'settings.view';
    $denied = 0;
    $db->responder = function ($sql, $params) use (&$denied, $perm) {
        $values = array_values((array)$params);
        if (false !== strpos($sql, 'INSERT INTO `auditLog`')
            && in_array('denied', $values, true)
            && in_array($perm, $values, true)
        ) {
            ++$denied;
        }
        return false !== strpos($sql, 'INSERT INTO `auditLog`') ? [] : null;
    };
    $user = (new User())->set('id', 7)->set('name', 'operator');
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    $GLOBALS['currentUser'] = $user;
    $granted = '' === (string)($argv[2] ?? '') ? [] : [(string)$argv[2]];
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $granted]);
    ob_start();
    register_shutdown_function(function () use (&$denied) {
        $body = (string)ob_get_clean();
        echo 'CODE=' . http_response_code() . "\n";
        echo 'DENIED=' . $denied . "\n";
        echo 'BODY=' . $body . "\n";
    });
    $class = 'apitoken' === $argv[1]
        ? UserManagement::class
        : NetworkManagement::class;
    $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    try {
        'apitoken' === $argv[1]
            ? $page->userAPITokenListPost()
            : $page->netprofilesexport();
    } catch (\Throwable $e) {
        // Past the gate the handler needs more than this fake gives it; that
        // is "allowed" for this test.
        echo 'PASSED_GATE ' . get_class($e) . "\n";
    }
    exit(0);
}

FogTestHarness::boot('inline-refusal-audit');
$t = new FogChecks();

/**
 * Runs one child.
 *
 * @param string $case  'apitoken' or 'profile'
 * @param string $perms the one permission user 7 holds, or ''
 *
 * @return array [code, denied rows, output]
 */
function inlineRefusalChild($case, $perms)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' ' . escapeshellarg($case) . ' ' . escapeshellarg($perms)
        . ' 2>&1';
    $out = (string)shell_exec($cmd);
    preg_match('/CODE=(\d+)/', $out, $code);
    preg_match('/DENIED=(\d+)/', $out, $den);
    return [
        isset($code[1]) ? (int)$code[1] : -1,
        isset($den[1]) ? (int)$den[1] : -1,
        $out
    ];
}

$cases = [
    'apitoken' => [
        'apitoken.view',
        'You do not have permission to view API tokens.',
        'API Token Failed'
    ],
    'profile' => [
        'settings.view',
        'You do not have permission to export the network profile.',
        'Network Profiles'
    ]
];
foreach ($cases as $case => $info) {
    list($perm, $error, $title) = $info;
    list($code, $denied, $out) = inlineRefusalChild($case, '');
    $t->check("$case without $perm: HTTP 403 ($code)", 403 === $code);
    $t->check(
        "$case without $perm: the old body, unchanged",
        false !== strpos($out, 'BODY=' . json_encode(
            ['error' => $error, 'title' => $title]
        ))
    );
    $t->check(
        "$case without $perm: one DENIED $perm audit row ($denied)",
        1 === $denied
    );
    list($code, $denied, $out) = inlineRefusalChild($case, $perm);
    $t->check(
        "$case with $perm: not refused ($code)",
        403 !== $code || false === strpos($out, $error)
    );
    $t->check("$case with $perm: no DENIED row ($denied)", 0 === $denied);
}

$t->finish();
